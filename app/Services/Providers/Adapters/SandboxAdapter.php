<?php

namespace App\Services\Providers\Adapters;

use App\Models\Transaction;
use App\Services\Providers\ProviderOrderResult;
use App\Services\Providers\ProviderStatusResult;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * In-house simulator for development, merchant sandbox keys and automated tests.
 * Amount rules (rupees): ending in .13 -> fails, ending in .17 -> stays pending, otherwise succeeds
 * once "paid" from the hosted page or after `auto_success_seconds` (setting, default 5).
 */
class SandboxAdapter extends BaseAdapter
{
    public function supportedServices(): array
    {
        return ['upi_intent', 'dynamic_qr', 'static_qr', 'upi_collect', 'payment_gateway', 'payment_link', 'imps', 'neft', 'upi_payout'];
    }

    public function createPayin(Transaction $txn): ProviderOrderResult
    {
        $pid = 'SBX'.Str::upper(Str::random(12));
        $vpa = 'mbnpay.sandbox@upi';
        $intent = 'upi://pay?pa='.$vpa.'&pn=MBNPAY&am='.Money::toRupees($txn->amount).'&tr='.$txn->txn_ref.'&cu=INR';
        Cache::put('sbx:'.$txn->txn_ref, ['created' => time()], 3600);
        return new ProviderOrderResult(true, $pid, $intent, $intent);
    }

    public function fetchPayinStatus(Transaction $txn): ProviderStatusResult
    {
        $state = Cache::get('sbx:'.$txn->txn_ref);
        if (! $state) {
            return ProviderStatusResult::unknown('Unknown sandbox order');
        }
        $paise = $txn->amount % 100;
        if ($paise === 13) {
            return new ProviderStatusResult(ProviderStatusResult::FAILED, message: 'Simulated failure');
        }
        $auto = (int) $this->setting('auto_success_seconds', 5);
        if ($paise === 17 || (empty($state['paid']) && time() - $state['created'] < $auto)) {
            return new ProviderStatusResult(ProviderStatusResult::PENDING);
        }
        return new ProviderStatusResult(
            ProviderStatusResult::SUCCESS, $txn->amount, 'INR', $txn->provider_order_id,
            'SBXPAY'.substr(md5($txn->txn_ref), 0, 10), (string) (400000000000 + crc32($txn->txn_ref) % 99999999999), 'upi'
        );
    }

    public function markPaid(Transaction $txn): void
    {
        $state = Cache::get('sbx:'.$txn->txn_ref, ['created' => time()]);
        $state['paid'] = true;
        Cache::put('sbx:'.$txn->txn_ref, $state, 3600);
    }

    public function verifyWebhook(Request $request): bool
    {
        $secret = (string) $this->cred('webhook_secret', 'sandbox');
        return hash_equals(hash_hmac('sha256', $request->getContent(), $secret), (string) $request->header('X-Sandbox-Signature'));
    }

    public function parseWebhook(Request $request): array
    {
        return [
            'event_key' => 'sandbox:'.$request->input('order_id').':'.$request->input('event_id', Str::uuid()),
            'provider_order_id' => null,
            'merchant_txn_ref' => $request->input('order_id'),
            'type' => 'payin',
        ];
    }

    public function refund(Transaction $txn, int $amount, string $refundRef, string $reason): ProviderStatusResult
    {
        return new ProviderStatusResult(ProviderStatusResult::SUCCESS, $amount, providerPaymentId: 'SBXRF'.Str::upper(Str::random(8)));
    }

    public function fetchRefundStatus(Transaction $txn, string $refundRef): ProviderStatusResult
    {
        return new ProviderStatusResult(ProviderStatusResult::SUCCESS);
    }

    public function createPayout(Transaction $txn): ProviderStatusResult
    {
        return new ProviderStatusResult(ProviderStatusResult::PENDING, $txn->amount, providerOrderId: 'SBXPO'.Str::upper(Str::random(10)));
    }

    public function fetchPayoutStatus(Transaction $txn): ProviderStatusResult
    {
        return new ProviderStatusResult(ProviderStatusResult::SUCCESS, $txn->amount, utr: (string) random_int(100000000000, 999999999999));
    }

    public function healthCheck(): array
    {
        return ['ok' => true, 'message' => 'Sandbox simulator'];
    }
}
