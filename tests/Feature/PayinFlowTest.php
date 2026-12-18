<?php

namespace Tests\Feature;

use App\Models\ApiCredential;
use App\Models\ApprovalRequest;
use App\Models\LedgerAccount;
use App\Models\MerchantService;
use App\Models\Provider;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ledger\LedgerService;
use App\Services\Payments\PayinService;
use App\Services\Security\RequestSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Services\Providers\Adapters\SandboxAdapter;
use App\Services\Providers\ProviderStatusResult;
use Tests\TestCase;

/**
 * End-to-end: signed API -> routing -> sandbox provider -> verification -> pricing -> ledger -> refund (maker-checker).
 * Run: php artisan test
 */
class PayinFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $merchant;
    private array $keys;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->merchant = User::where('email', 'merchant@demo.mbnpay.in')->firstOrFail();
        $issued = ApiCredential::issue($this->merchant, 'live');
        $issued['credential']->update(['status' => 'active', 'payin_enabled' => true, 'ip_whitelist' => ['127.0.0.1']]);
        $this->keys = $issued;
    }

    private function signed(string $uri, array $body)
    {
        $raw = json_encode($body);
        $ts = (string) time();
        return $this->call('POST', $uri, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->keys['token'],
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_SIGNATURE' => RequestSigner::sign($this->keys['secret'], $ts, $raw),
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
        ], $raw);
    }

    private function order(string $id, string $amount = '1000.00')
    {
        return $this->signed('/api/v1/payin/orders', ['order_id' => $id, 'amount' => $amount, 'name' => 'Ravi', 'mobile' => '9876543210', 'email' => 'ravi@example.com']);
    }

    public function test_full_payin_lifecycle_posts_balanced_ledger(): void
    {
        $this->order('ORD1')->assertCreated()->assertJsonPath('data.order_id', 'ORD1');
        $txn = Transaction::where('merchant_order_id', 'ORD1')->firstOrFail();
        $this->assertSame('pending', $txn->status);

        // Unverified: no money moves.
        $wallet = app(LedgerService::class)->userAccount($this->merchant, 'payin_wallet');
        $this->assertSame(0, (int) $wallet->fresh()->balance);

        // Simulate the customer paying, then verify (as a webhook would trigger).
        $txn->providerAccount->adapter()->markPaid($txn);
        app(PayinService::class)->verify($txn->fresh(), 'webhook');
        $txn->refresh();

        $this->assertSame('success', $txn->status);
        $this->assertSame(1500, $txn->charge);      // 1.5% of ₹1000
        $this->assertSame(270, $txn->gst);
        $this->assertSame(300, $txn->partner_commission); // 20% of charge to partner
        $this->assertSame(100000 - 1770, (int) $wallet->fresh()->balance);

        // Verifying again must not double-credit.
        app(PayinService::class)->verify($txn, 'reconciliation');
        $this->assertSame(100000 - 1770, (int) $wallet->fresh()->balance);

        // Every account balance equals the sum of its entries.
        LedgerAccount::all()->each(fn ($a) => $this->assertTrue(app(LedgerService::class)->verifyAccount($a)['ok'], $a->code));

        // Status API
        $this->signed('/api/v1/payin/status', ['order_id' => 'ORD1'])->assertOk()->assertJsonPath('data.status', 'Credit');
    }

    public function test_security_controls(): void
    {
        // Replay is rejected
        $raw = json_encode(['order_id' => 'R1', 'amount' => '10', 'name' => 'A', 'mobile' => '9876543210', 'email' => 'a@b.co']);
        $ts = (string) time();
        $h = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->keys['token'], 'HTTP_X_TIMESTAMP' => $ts, 'HTTP_X_SIGNATURE' => RequestSigner::sign($this->keys['secret'], $ts, $raw), 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'];
        $this->call('POST', '/api/v1/payin/orders', [], [], [], $h, $raw)->assertCreated();
        $this->call('POST', '/api/v1/payin/orders', [], [], [], $h, $raw)->assertStatus(401)->assertJsonPath('error_code', 'REQUEST_REPLAYED');

        // Wrong secret
        $h['HTTP_X_SIGNATURE'] = RequestSigner::sign('wrong', $ts, $raw);
        $this->call('POST', '/api/v1/payin/orders', [], [], [], $h, $raw)->assertJsonPath('error_code', 'SIGNATURE_INVALID');

        // Non-whitelisted IP
        $h['HTTP_X_SIGNATURE'] = RequestSigner::sign($this->keys['secret'], (string) (time() - 1), $raw);
        $h['HTTP_X_TIMESTAMP'] = (string) (time() - 1);
        $h['REMOTE_ADDR'] = '10.9.9.9';
        $this->call('POST', '/api/v1/payin/orders', [], [], [], $h, $raw)->assertJsonPath('error_code', 'IP_NOT_WHITELISTED');
    }

    public function test_every_control_level_is_enforced(): void
    {
        // Service suspended for merchant
        MerchantService::where('user_id', $this->merchant->id)->update(['status' => 'suspended']);
        $this->order('C1')->assertStatus(403)->assertJsonPath('error_code', 'SERVICE_SUSPENDED');
        MerchantService::where('user_id', $this->merchant->id)->update(['status' => 'active']);

        // Provider disabled -> no provider available, even though merchant & API are active
        Provider::where('code', 'sandbox')->update(['is_active' => false]);
        $this->order('C2')->assertStatus(503)->assertJsonPath('error_code', 'NO_PROVIDER_AVAILABLE');
        Provider::where('code', 'sandbox')->update(['is_active' => true]);

        // Merchant suspended -> API keys still active but transaction refused
        $this->merchant->update(['status' => 'suspended']);
        $this->order('C3')->assertStatus(403)->assertJsonPath('error_code', 'ACCOUNT_SUSPENDED');
        $this->merchant->update(['status' => 'active']);

        // Pay-in API switch off
        $this->keys['credential']->update(['payin_enabled' => false]);
        $this->order('C4')->assertStatus(403)->assertJsonPath('error_code', 'PAYIN_API_DISABLED');
    }

    public function test_duplicate_order_id_is_idempotent_then_rejected(): void
    {
        $a = $this->order('DUP1')->assertCreated()->json('data.mbnpay_ref');
        $b = $this->order('DUP1')->assertCreated()->json('data.mbnpay_ref');
        $this->assertSame($a, $b, 'resending a pending order returns the same order');

        $txn = Transaction::where('merchant_order_id', 'DUP1')->first();
        $txn->providerAccount->adapter()->markPaid($txn);
        app(PayinService::class)->verify($txn, 'webhook');
        $this->order('DUP1')->assertStatus(409)->assertJsonPath('error_code', 'DUPLICATE_ORDER');
    }

    public function test_amount_mismatch_goes_to_review_not_wallet(): void
    {
        config(['mbnpay.adapters.sandbox' => WrongAmountAdapter::class]);
        $this->order('MIS1', '500.00')->assertCreated();
        $txn = Transaction::where('merchant_order_id', 'MIS1')->first();

        app(PayinService::class)->verify($txn, 'webhook');

        $this->assertSame('under_review', $txn->fresh()->status);
        $this->assertSame(0, (int) app(LedgerService::class)->userAccount($this->merchant, 'payin_wallet')->fresh()->balance);
    }

    public function test_refund_requires_a_different_checker(): void
    {
        $this->order('RF1')->assertCreated();
        $txn = Transaction::where('merchant_order_id', 'RF1')->first();
        $txn->providerAccount->adapter()->markPaid($txn);
        app(PayinService::class)->verify($txn, 'webhook');

        $maker = User::where('type', 'super_admin')->first();
        $this->actingAs($maker, 'sanctum')->postJson('/api/admin/refunds', ['txn_ref' => $txn->txn_ref, 'amount' => '400', 'reason' => 'Customer cancelled'])->assertCreated();

        $approval = ApprovalRequest::where('action', 'refund')->latest()->first();
        $this->actingAs($maker, 'sanctum')->postJson("/api/admin/approvals/{$approval->id}/decide", ['decision' => 'approve'])
            ->assertStatus(403)->assertJsonPath('error_code', 'MAKER_CANNOT_APPROVE');

        $checker = new User(['type' => 'sub_admin', 'user_code' => User::nextUserCode(), 'name' => 'Checker', 'email' => 'c@x.in', 'mobile' => '9111111111', 'status' => 'active', 'kyc_status' => 'approved', 'role_id' => Role::where('slug', 'finance-checker')->value('id')]);
        $checker->password = 'x';
        $checker->save();

        $before = (int) app(LedgerService::class)->userAccount($this->merchant, 'payin_wallet')->balance;
        $this->actingAs($checker, 'sanctum')->postJson("/api/admin/approvals/{$approval->id}/decide", ['decision' => 'approve'])->assertOk();

        $this->assertSame('partially_refunded', $txn->fresh()->status);
        $this->assertSame($before - 40000, (int) app(LedgerService::class)->userAccount($this->merchant, 'payin_wallet')->fresh()->balance);

        // Cannot refund more than what is left
        $this->actingAs($maker, 'sanctum')->postJson('/api/admin/refunds', ['txn_ref' => $txn->txn_ref, 'amount' => '700', 'reason' => 'Too much'])
            ->assertJsonPath('error_code', 'REFUND_EXCEEDS_BALANCE');
    }
}

/** Provider that claims the customer paid ₹1 more than the order. */
class WrongAmountAdapter extends SandboxAdapter
{
    public function fetchPayinStatus(Transaction $txn): ProviderStatusResult
    {
        return new ProviderStatusResult(ProviderStatusResult::SUCCESS, $txn->amount + 100, 'INR', null, 'X', '999999999999', 'upi');
    }
}
