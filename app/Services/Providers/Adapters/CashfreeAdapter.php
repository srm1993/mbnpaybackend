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
 * Cashfree Payment Gateway (PG) adapter.
 *
 * Credentials (provider account): client_id, client_secret
 * Settings: api_version (default 2025-01-01), upi_channel (link|qrcode, default link)
 *
 * Flow: POST /orders -> payment_session_id -> POST /orders/sessions (Order Pay, UPI) -> deep link / QR.
 * Order Pay (S2S) must be enabled on the Cashfree account. Without it, the adapter falls back to
 * returning Cashfree's hosted checkout link.
 * Status: GET /orders/{id} + GET /orders/{id}/payments (bank_reference = UTR).
 * Webhook: x-webhook-signature = base64(HMAC_SHA256(x-webhook-timestamp + raw_body, client_secret)).
 */
class CashfreeAdapter extends BaseAdapter
{
    public function supportedServices(): array
    {
        return ['upi_intent', 'dynamic_qr', 'upi_collect', 'payment_gateway', 'payment_link'];
    }

    protected function baseUrl(): string
    {
        if ($this->account->base_url) {
            return rtrim($this->account->base_url, '/');
        }
        return $this->account->environment === 'production' ? 'https://api.cashfree.com/pg' : 'https://sandbox.cashfree.com/pg';
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->acceptJson()
            ->timeout(20)
            ->withHeaders([
                'x-client-id' => $this->cred('client_id'),
                'x-client-secret' => $this->cred('client_secret'),
                'x-api-version' => $this->setting('api_version', '2025-01-01'),
            ]);
    }

    public function createPayin(Transaction $txn): ProviderOrderResult
    {
        $customer = $txn->customer ?? [];
        $orderId = $txn->txn_ref; // our reference is the Cashfree order_id

        try {
            $res = $this->http()->withHeaders(['x-request-id' => $orderId])->post('/orders', [
                'order_id' => $orderId,
                'order_amount' => (float) Money::toRupees($txn->amount),
                'order_currency' => 'INR',
                'customer_details' => [
                    'customer_id' => 'U'.$txn->user_id.'_'.substr(md5((string) ($customer['mobile'] ?? $orderId)), 0, 10),
                    'customer_name' => $customer['name'] ?? null,
                    'customer_email' => $customer['email'] ?? null,
                    'customer_phone' => $customer['mobile'] ?? '9999999999',
                ],
                'order_meta' => [
                    'notify_url' => $this->callbackUrl(),
                    'payment_methods' => 'upi',
                ],
                'order_expiry_time' => now()->addMinutes(config('mbnpay.payin_expiry_minutes'))->toIso8601String(),
            ]);
        } catch (ConnectionException $e) {
            // Timeout: Cashfree MAY have created the order. Not safe to fail over.
            return new ProviderOrderResult(false, error: 'Provider timeout: '.$e->getMessage(), safeToRetry: false);
        }

        if (! $res->successful()) {
            // 4xx validation errors mean nothing was created -> safe to try another provider.
            return new ProviderOrderResult(false, error: $res->json('message') ?? 'Order creation failed', raw: (array) $res->json(), safeToRetry: $res->clientError() && $res->status() !== 409);
        }

        $sessionId = $res->json('payment_session_id');
        $cfOrderId = (string) $res->json('cf_order_id');

        // Try S2S Order Pay to get a UPI deep link / QR.
        $channel = $txn->service?->code === 'dynamic_qr' ? 'qrcode' : $this->setting('upi_channel', 'link');
        try {
            $pay = $this->http()->post('/orders/sessions', [
                'payment_session_id' => $sessionId,
                'payment_method' => ['upi' => ['channel' => $channel]],
            ]);
            if ($pay->successful()) {
                $payload = $pay->json('data.payload');
                $link = is_array($payload) ? ($payload['default'] ?? reset($payload)) : $payload;
                // A UPI deep link doubles as the QR payload (Cashfree returns a QR image for channel=qrcode).
                return new ProviderOrderResult(true, $cfOrderId, $link, $link, raw: ['order' => $res->json(), 'pay' => $pay->json()]);
            }
        } catch (ConnectionException) {
            // fall through to hosted checkout
        }

        // Fallback: hosted page that opens Cashfree checkout with the session id.
        $hosted = route('hosted.pay', ['txnRef' => $txn->txn_ref]);
        return new ProviderOrderResult(true, $cfOrderId, $hosted, null, raw: ['order' => $res->json(), 'payment_session_id' => $sessionId]);
    }

    public function fetchPayinStatus(Transaction $txn): ProviderStatusResult
    {
        try {
            $order = $this->http()->get('/orders/'.$txn->txn_ref);
            if (! $order->successful()) {
                return ProviderStatusResult::unknown('Order lookup failed: HTTP '.$order->status(), (array) $order->json());
            }
            $payments = $this->http()->get('/orders/'.$txn->txn_ref.'/payments');
        } catch (ConnectionException $e) {
            return ProviderStatusResult::unknown('Provider unreachable: '.$e->getMessage());
        }

        $orderStatus = $order->json('order_status'); // ACTIVE | PAID | EXPIRED | TERMINATED
        $list = collect($payments->successful() ? $payments->json() : []);
        $paid = $list->firstWhere('payment_status', 'SUCCESS');
        $raw = ['order' => $order->json(), 'payments' => $payments->json()];

        if ($orderStatus === 'PAID' && $paid) {
            return new ProviderStatusResult(
                ProviderStatusResult::SUCCESS,
                Money::toPaise(number_format((float) $paid['payment_amount'], 2, '.', '')),
                $paid['payment_currency'] ?? $order->json('order_currency'),
                (string) $order->json('cf_order_id'),
                (string) ($paid['cf_payment_id'] ?? ''),
                $paid['bank_reference'] ?? null,
                $paid['payment_group'] ?? 'upi',
                raw: $raw,
            );
        }
        if (in_array($orderStatus, ['EXPIRED', 'TERMINATED'], true)) {
            $failed = $list->firstWhere('payment_status', 'FAILED');
            return new ProviderStatusResult(ProviderStatusResult::FAILED, message: $failed['payment_message'] ?? 'Order '.$orderStatus, raw: $raw);
        }
        return new ProviderStatusResult(ProviderStatusResult::PENDING, raw: $raw);
    }

    public function verifyWebhook(Request $request): bool
    {
        $ts = (string) $request->header('x-webhook-timestamp');
        $sig = (string) $request->header('x-webhook-signature');
        if ($ts === '' || $sig === '') {
            return false;
        }
        $expected = base64_encode(hash_hmac('sha256', $ts.$request->getContent(), (string) $this->cred('client_secret'), true));
        return hash_equals($expected, $sig);
    }

    public function parseWebhook(Request $request): array
    {
        $orderId = $request->input('data.order.order_id');
        $paymentId = $request->input('data.payment.cf_payment_id');
        $type = (string) $request->input('type', 'unknown');
        return [
            'event_key' => 'cashfree:'.$type.':'.$orderId.':'.($paymentId ?? sha1($request->getContent())),
            'provider_order_id' => null,
            'merchant_txn_ref' => $orderId,
            'type' => str_contains($type, 'REFUND') ? 'refund' : 'payin',
        ];
    }

    public function refund(Transaction $txn, int $amount, string $refundRef, string $reason): ProviderStatusResult
    {
        try {
            $res = $this->http()->post('/orders/'.$txn->txn_ref.'/refunds', [
                'refund_amount' => (float) Money::toRupees($amount),
                'refund_id' => $refundRef,
                'refund_note' => mb_substr($reason, 0, 100),
            ]);
        } catch (ConnectionException $e) {
            return ProviderStatusResult::unknown('Provider unreachable: '.$e->getMessage());
        }
        if (! $res->successful()) {
            return new ProviderStatusResult(ProviderStatusResult::FAILED, message: $res->json('message'), raw: (array) $res->json());
        }
        $status = match ($res->json('refund_status')) {
            'SUCCESS' => ProviderStatusResult::SUCCESS,
            'CANCELLED', 'FAILED' => ProviderStatusResult::FAILED,
            default => ProviderStatusResult::PENDING,
        };
        return new ProviderStatusResult($status, $amount, providerPaymentId: (string) $res->json('cf_refund_id'), raw: (array) $res->json());
    }

    public function fetchRefundStatus(Transaction $txn, string $refundRef): ProviderStatusResult
    {
        try {
            $res = $this->http()->get('/orders/'.$txn->txn_ref.'/refunds/'.$refundRef);
        } catch (ConnectionException $e) {
            return ProviderStatusResult::unknown('Provider unreachable: '.$e->getMessage());
        }
        if (! $res->successful()) {
            return ProviderStatusResult::unknown('Refund lookup failed: HTTP '.$res->status(), (array) $res->json());
        }
        $status = match ($res->json('refund_status')) {
            'SUCCESS' => ProviderStatusResult::SUCCESS,
            'CANCELLED', 'FAILED' => ProviderStatusResult::FAILED,
            default => ProviderStatusResult::PENDING,
        };
        return new ProviderStatusResult($status, utr: $res->json('refund_arn'), raw: (array) $res->json());
    }

    public function healthCheck(): array
    {
        try {
            // A lookup of a non-existent order returns 404 with valid credentials, 401 with invalid ones.
            $res = $this->http()->get('/orders/mbnpay_healthcheck_'.time());
            return ['ok' => $res->status() !== 401 && $res->status() < 500, 'http_status' => $res->status(), 'message' => $res->json('message')];
        } catch (ConnectionException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}
