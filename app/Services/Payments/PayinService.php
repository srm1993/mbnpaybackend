<?php

namespace App\Services\Payments;

use App\Models\ApiCredential;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ledger\LedgerService;
use App\Services\Pricing\PricingEngine;
use App\Services\Providers\ProviderStatusResult;
use App\Services\Routing\RoutingEngine;
use App\Support\ApiError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PayinService
{
    /** States in which money has already been decided; never re-verified. */
    private const SETTLED = ['success', 'failed', 'refunded', 'partially_refunded'];

    public function __construct(
        private TransactionAuthorizer $authorizer,
        private RoutingEngine $router,
        private PricingEngine $pricing,
        private LedgerService $ledger,
        private WebhookDispatcher $webhooks,
    ) {}

    /**
     * Create a pay-in order. Idempotent on (user, merchant_order_id): re-sending the id of a still-pending
     * order returns that same order; re-sending the id of a completed order is rejected.
     */
    public function create(User $user, array $data, ?ApiCredential $cred = null, string $channel = 'api', ?string $ip = null): Transaction
    {
        $serviceCode = $data['service'] ?? 'upi_intent';
        $amount = (int) $data['amount_paise'];

        $existing = Transaction::where('user_id', $user->id)->where('direction', 'payin')->where('merchant_order_id', $data['order_id'])->first();
        if ($existing) {
            if (in_array($existing->status, ['created', 'pending'], true) && $existing->amount === $amount) {
                return $existing;
            }
            throw ApiError::make('DUPLICATE_ORDER', 'This order_id was already used.', 409);
        }

        [$service, $assignment] = $this->authorizer->authorize($user, $serviceCode, $amount, 'payin', $cred);

        // Pre-check pricing exists so we fail before touching a provider.
        $tried = [];
        $lastError = 'No provider could accept the order.';
        for ($attempt = 0; $attempt < 3; $attempt++) {
            [$account, $reason] = $this->router->choose($user, $service, $assignment, $amount, ['state' => $data['state'] ?? null], $tried);
            $this->pricing->resolveRule($user, $service, $amount, $account);

            try {
                $txn = Transaction::create([
                    'txn_ref' => Transaction::newRef('payin'),
                    'user_id' => $user->id,
                    'partner_id' => $user->parent_id,
                    'direction' => 'payin',
                    'service_id' => $service->id,
                    'provider_account_id' => $account->id,
                    'merchant_order_id' => $data['order_id'],
                    'amount' => $amount,
                    'customer' => array_filter(['name' => $data['name'] ?? null, 'mobile' => $data['mobile'] ?? null, 'email' => $data['email'] ?? null]),
                    'status' => 'created',
                    'channel' => $channel,
                    'ip' => $ip,
                    'meta' => ['routing' => $reason, 'attempt' => $attempt + 1, 'udf' => $data['udf'] ?? null],
                    'expires_at' => now()->addMinutes(config('mbnpay.payin_expiry_minutes')),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw ApiError::make('DUPLICATE_ORDER', 'This order_id was already used.', 409);
            }
            $txn->histories()->create(['to_status' => 'created', 'source' => $channel, 'note' => "Routed via {$reason}"]);
            $txn->setRelation('service', $service);

            $result = $account->adapter()->createPayin($txn);

            if ($result->ok) {
                $meta = $txn->meta ?? [];
                if (isset($result->raw['payment_session_id'])) {
                    $meta['provider'] = ['payment_session_id' => $result->raw['payment_session_id']];
                }
                $txn->fill([
                    'meta' => $meta,
                    'provider_order_id' => $result->providerOrderId,
                    'payment_url' => $result->paymentUrl,
                    'qr_payload' => $result->qrPayload,
                ]);
                $txn->moveTo('pending', 'provider', 'Order created at provider');
                return $txn;
            }

            // Provider refused. Only fail over if the provider definitely created nothing.
            $txn->failure_reason = mb_substr((string) $result->error, 0, 250);
            if ($result->safeToRetry) {
                $txn->merchant_order_id = $txn->merchant_order_id.'#failover'.($attempt + 1);
                $txn->moveTo('failed', 'provider', 'Creation rejected, failing over: '.$result->error, $result->raw);
                $tried[] = $account->id;
                $lastError = (string) $result->error;
                continue;
            }

            // Ambiguous (e.g. timeout): keep it pending so reconciliation can find out what happened.
            $txn->moveTo('under_review', 'provider', 'Ambiguous creation result: '.$result->error, $result->raw);
            throw ApiError::make('PROVIDER_UNCERTAIN', 'The payment could not be confirmed. Check order status shortly.', 502, ['order_id' => $data['order_id']]);
        }

        throw ApiError::make('PROVIDER_ERROR', 'Payment could not be started: '.$lastError, 502);
    }

    /**
     * Ask the provider for the authoritative status and apply it. Safe to call any number of times
     * from webhooks, the status API, reconciliation or admins - the ledger posting is idempotent and
     * the row is locked while deciding.
     */
    public function verify(Transaction $txn, string $source = 'reconciliation', ?int $actorId = null): Transaction
    {
        // 'expired' and 'under_review' are re-checkable: a late provider success must still be honoured.
        if ($txn->direction !== 'payin' || in_array($txn->status, self::SETTLED, true)) {
            return $txn;
        }

        $account = $txn->providerAccount; // always the original provider
        $status = $account->adapter()->fetchPayinStatus($txn);

        return DB::transaction(function () use ($txn, $status, $source, $actorId) {
            /** @var Transaction $locked */
            $locked = Transaction::whereKey($txn->id)->lockForUpdate()->first();
            if (in_array($locked->status, self::SETTLED, true)) {
                return $locked;
            }
            if ($locked->status === 'under_review' && $source !== 'admin') {
                return $locked; // needs a human
            }

            if ($status->status === ProviderStatusResult::SUCCESS) {
                return $this->markSuccess($locked, $status, $source, $actorId);
            }

            if ($status->status === ProviderStatusResult::FAILED && $locked->status !== 'expired') {
                $locked->failure_reason = $status->message;
                $locked->moveTo('failed', $source, $status->message, $status->raw, $actorId);
                DB::afterCommit(fn () => $this->webhooks->dispatch($locked->fresh(), 'payin.failed'));
                return $locked;
            }

            if ($status->status === ProviderStatusResult::PENDING && $locked->status === 'pending' && $locked->expires_at && $locked->expires_at->lt(now()->subMinutes(10))) {
                // Provider still says unpaid long after expiry: expire locally. A late success webhook will
                // still be honoured: verify() keeps re-checking 'expired' orders.
                $locked->moveTo('expired', $source, 'Expired without payment', $status->raw, $actorId);
            }
            return $locked;
        });
    }

    private function markSuccess(Transaction $txn, ProviderStatusResult $s, string $source, ?int $actorId): Transaction
    {
        // Validate what the provider says against what we asked for.
        if ($s->amount !== null && $s->amount !== (int) $txn->amount) {
            $txn->moveTo('under_review', $source, "Amount mismatch: expected {$txn->amount}, provider {$s->amount}", $s->raw, $actorId);
            Log::warning('Payin amount mismatch', ['txn' => $txn->txn_ref, 'provider_amount' => $s->amount]);
            return $txn;
        }
        if ($s->currency && strtoupper($s->currency) !== 'INR') {
            $txn->moveTo('under_review', $source, 'Currency mismatch: '.$s->currency, $s->raw, $actorId);
            return $txn;
        }
        if ($s->utr && Transaction::where('utr', $s->utr)->where('id', '!=', $txn->id)->where('direction', 'payin')->exists()) {
            $txn->moveTo('under_review', $source, 'Duplicate UTR '.$s->utr, $s->raw, $actorId);
            return $txn;
        }

        $txn->loadMissing('user', 'service', 'providerAccount');
        // Price at creation time so a pricing change between order and payment does not affect it.
        [$b, $snapshot, $rule] = $this->pricing->quote($txn->user, $txn->service, $txn->amount, $txn->providerAccount, 'payin', $txn->created_at);

        $txn->fill([
            'utr' => $s->utr,
            'provider_payment_id' => $s->providerPaymentId,
            'payment_method' => $s->paymentMethod,
            'charge' => $b['charge'],
            'gst' => $b['gst'],
            'partner_commission' => $txn->partner_id ? $b['partner_commission'] : 0,
            'provider_cost' => $b['provider_cost'],
            'platform_revenue' => $b['platform_revenue'] + ($txn->partner_id ? 0 : $b['partner_commission']),
            'net_amount' => $b['net_amount'],
            'pricing_rule_id' => $rule->id,
            'pricing_snapshot' => $snapshot,
            'verified_at' => now(),
        ]);
        $txn->moveTo('success', $source, 'Verified with provider', $s->raw, $actorId);

        $this->postPayinLedger($txn);

        DB::afterCommit(fn () => $this->webhooks->dispatch($txn->fresh(), 'payin.success'));
        return $txn;
    }

    /**
     * Dr Provider clearing   amount
     *   Cr Merchant pay-in wallet  net
     *   Cr GST payable             gst
     *   Cr Partner commission      commission
     *   Cr Platform revenue        charge - commission
     * Dr Provider cost expense  provider_cost
     *   Cr Provider clearing       provider_cost
     */
    public function postPayinLedger(Transaction $txn): void
    {
        $txn->loadMissing('user', 'partner', 'providerAccount');
        $clearing = $this->ledger->providerClearing($txn->providerAccount);
        $lines = [
            ['account' => $clearing, 'direction' => 'debit', 'amount' => $txn->amount, 'narration' => 'Collection '.$txn->txn_ref],
            ['account' => $this->ledger->userAccount($txn->user, 'payin_wallet'), 'direction' => 'credit', 'amount' => $txn->net_amount, 'narration' => 'Pay-in '.$txn->merchant_order_id.' UTR '.$txn->utr],
            ['account' => $this->ledger->platform('gst_payable'), 'direction' => 'credit', 'amount' => $txn->gst],
            ['account' => $this->ledger->platform('revenue'), 'direction' => 'credit', 'amount' => $txn->charge - $txn->partner_commission],
            ['account' => $this->ledger->platform('provider_cost'), 'direction' => 'debit', 'amount' => $txn->provider_cost],
            ['account' => $clearing, 'direction' => 'credit', 'amount' => $txn->provider_cost],
        ];
        if ($txn->partner_commission > 0 && $txn->partner) {
            $lines[] = ['account' => $this->ledger->userAccount($txn->partner, 'commission_wallet'), 'direction' => 'credit', 'amount' => $txn->partner_commission, 'narration' => 'Commission on '.$txn->txn_ref];
        }

        $this->ledger->post('payin:'.$txn->id.':success', 'payin_success', 'Pay-in '.$txn->txn_ref, $lines, ['transaction_id' => $txn->id]);
    }
}
