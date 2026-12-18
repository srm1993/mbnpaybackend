<?php

namespace App\Services\Providers\Adapters;

use App\Models\Transaction;
use App\Services\Providers\ProviderOrderResult;
use App\Services\Providers\ProviderStatusResult;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * VirtuPay adapter - CONFIGURATION-DRIVEN.
 *
 * VirtuPay's API specification was not available when this was written, so every endpoint path,
 * field name and status value is read from the provider account's `settings` JSON. Once you have
 * VirtuPay's API document, fill the settings from the Admin panel (or replace the mapping below).
 *
 * Expected settings (example):
 * {
 *   "create_path": "/upi/intent/create",
 *   "status_path": "/upi/status",
 *   "refund_path": "/upi/refund",
 *   "auth": "header",                       // header | bearer | basic
 *   "fields": {"order_id":"orderId","amount":"amount","amount_unit":"rupees","name":"customerName",
 *              "mobile":"customerMobile","email":"customerEmail","callback":"callbackUrl"},
 *   "response": {"intent":"data.intentUrl","qr":"data.qrString","provider_order_id":"data.txnId",
 *                "status":"data.status","amount":"data.amount","utr":"data.utr"},
 *   "status_map": {"SUCCESS":"success","FAILED":"failed","PENDING":"pending"},
 *   "webhook": {"signature_header":"X-Signature","algo":"sha256","encoding":"hex","order_field":"orderId","event_field":"txnId"}
 * }
 * Credentials: api_key, api_secret, merchant_id
 */
class VirtuPayAdapter extends BaseAdapter
{
    public function supportedServices(): array
    {
        return ['upi_intent', 'dynamic_qr', 'static_qr', 'upi_collect'];
    }

    protected function http(): PendingRequest
    {
        $req = Http::baseUrl(rtrim((string) ($this->account->base_url ?? ''), '/'))->acceptJson()->timeout(20);
        return match ($this->setting('auth', 'header')) {
            'bearer' => $req->withToken((string) $this->cred('api_key')),
            'basic' => $req->withBasicAuth((string) $this->cred('api_key'), (string) $this->cred('api_secret')),
            default => $req->withHeaders([
                'X-Api-Key' => $this->cred('api_key'),
                'X-Api-Secret' => $this->cred('api_secret'),
                'X-Merchant-Id' => $this->cred('merchant_id'),
            ]),
        };
    }

    protected function f(string $key, string $default): string
    {
        return $this->setting('fields', [])[$key] ?? $default;
    }

    protected function r(string $key, string $default): string
    {
        return $this->setting('response', [])[$key] ?? $default;
    }

    protected function amountOut(int $paise): float|int
    {
        return $this->f('amount_unit', 'rupees') === 'paise' ? $paise : (float) Money::toRupees($paise);
    }

    protected function amountIn(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        return $this->f('amount_unit', 'rupees') === 'paise' ? (int) $value : Money::toPaise(number_format((float) $value, 2, '.', ''));
    }

    protected function mapStatus(?string $s): string
    {
        $map = $this->setting('status_map', ['SUCCESS' => 'success', 'FAILED' => 'failed', 'PENDING' => 'pending']);
        return $map[strtoupper((string) $s)] ?? ProviderStatusResult::PENDING;
    }

    public function createPayin(Transaction $txn): ProviderOrderResult
    {
        if (! $this->account->base_url || ! $this->setting('create_path')) {
            return new ProviderOrderResult(false, error: 'VirtuPay account is not configured (base_url / create_path).', safeToRetry: true);
        }
        $c = $txn->customer ?? [];
        try {
            $res = $this->http()->post($this->setting('create_path'), [
                $this->f('order_id', 'orderId') => $txn->txn_ref,
                $this->f('amount', 'amount') => $this->amountOut($txn->amount),
                $this->f('name', 'customerName') => $c['name'] ?? null,
                $this->f('mobile', 'customerMobile') => $c['mobile'] ?? null,
                $this->f('email', 'customerEmail') => $c['email'] ?? null,
                $this->f('callback', 'callbackUrl') => $this->callbackUrl(),
            ]);
        } catch (ConnectionException $e) {
            return new ProviderOrderResult(false, error: 'Provider timeout: '.$e->getMessage(), safeToRetry: false);
        }
        if (! $res->successful()) {
            return new ProviderOrderResult(false, error: $res->json('message') ?? 'VirtuPay order failed', raw: (array) $res->json(), safeToRetry: $res->clientError());
        }
        return new ProviderOrderResult(
            true,
            (string) data_get($res->json(), $this->r('provider_order_id', 'data.txnId')),
            data_get($res->json(), $this->r('intent', 'data.intentUrl')),
            data_get($res->json(), $this->r('qr', 'data.qrString')),
            raw: (array) $res->json(),
        );
    }

    public function fetchPayinStatus(Transaction $txn): ProviderStatusResult
    {
        if (! $this->setting('status_path')) {
            return ProviderStatusResult::unknown('VirtuPay status_path not configured.');
        }
        try {
            $res = $this->http()->post($this->setting('status_path'), [$this->f('order_id', 'orderId') => $txn->txn_ref]);
        } catch (ConnectionException $e) {
            return ProviderStatusResult::unknown('Provider unreachable: '.$e->getMessage());
        }
        if (! $res->successful()) {
            return ProviderStatusResult::unknown('Status lookup failed: HTTP '.$res->status(), (array) $res->json());
        }
        $j = (array) $res->json();
        return new ProviderStatusResult(
            $this->mapStatus(data_get($j, $this->r('status', 'data.status'))),
            $this->amountIn(data_get($j, $this->r('amount', 'data.amount'))),
            'INR',
            (string) data_get($j, $this->r('provider_order_id', 'data.txnId')),
            null,
            data_get($j, $this->r('utr', 'data.utr')),
            'upi',
            raw: $j,
        );
    }

    public function verifyWebhook(Request $request): bool
    {
        $cfg = $this->setting('webhook', []);
        $sig = (string) $request->header($cfg['signature_header'] ?? 'X-Signature');
        if ($sig === '') {
            return false;
        }
        $secret = (string) ($this->cred('webhook_secret') ?? $this->cred('api_secret'));
        $raw = hash_hmac($cfg['algo'] ?? 'sha256', $request->getContent(), $secret, true);
        $expected = ($cfg['encoding'] ?? 'hex') === 'base64' ? base64_encode($raw) : bin2hex($raw);
        return hash_equals($expected, strtolower($sig)) || hash_equals($expected, $sig);
    }

    public function parseWebhook(Request $request): array
    {
        $cfg = $this->setting('webhook', []);
        $orderId = data_get($request->all(), $cfg['order_field'] ?? 'orderId');
        $eventId = data_get($request->all(), $cfg['event_field'] ?? 'txnId') ?? sha1($request->getContent());
        return [
            'event_key' => 'virtupay:'.$orderId.':'.$eventId.':'.data_get($request->all(), $this->r('status', 'data.status')),
            'provider_order_id' => null,
            'merchant_txn_ref' => $orderId,
            'type' => 'payin',
        ];
    }

    public function refund(Transaction $txn, int $amount, string $refundRef, string $reason): ProviderStatusResult
    {
        if (! $this->setting('refund_path')) {
            return new ProviderStatusResult(ProviderStatusResult::FAILED, message: 'Refunds are not supported / configured for VirtuPay.');
        }
        try {
            $res = $this->http()->post($this->setting('refund_path'), [
                $this->f('order_id', 'orderId') => $txn->txn_ref,
                'refundId' => $refundRef,
                $this->f('amount', 'amount') => $this->amountOut($amount),
                'reason' => $reason,
            ]);
        } catch (ConnectionException $e) {
            return ProviderStatusResult::unknown('Provider unreachable: '.$e->getMessage());
        }
        return new ProviderStatusResult($res->successful() ? $this->mapStatus(data_get($res->json(), $this->r('status', 'data.status'))) : ProviderStatusResult::FAILED, $amount, raw: (array) $res->json());
    }

    public function healthCheck(): array
    {
        if (! $this->account->base_url) {
            return ['ok' => false, 'message' => 'base_url not set'];
        }
        try {
            $res = $this->http()->get('/');
            return ['ok' => $res->status() < 500 && $res->status() !== 401, 'http_status' => $res->status()];
        } catch (ConnectionException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}
