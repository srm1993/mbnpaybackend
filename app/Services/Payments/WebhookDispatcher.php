<?php

namespace App\Services\Payments;

use App\Jobs\DeliverWebhookJob;
use App\Models\Transaction;
use App\Models\WebhookDelivery;
use App\Support\Money;
use Illuminate\Support\Str;

/** Queues signed webhooks to the merchant's configured URL. */
class WebhookDispatcher
{
    public function dispatch(Transaction $txn, string $event): ?WebhookDelivery
    {
        $cred = $txn->user->apiCredentials()->where('status', 'active')->latest()->first();
        $url = $txn->direction === 'payout'
            ? ($cred?->payout_webhook_url ?: $cred?->payin_webhook_url)
            : $cred?->payin_webhook_url;
        if (! $url) {
            return null;
        }

        $delivery = WebhookDelivery::create([
            'event_id' => (string) Str::uuid(),
            'user_id' => $txn->user_id,
            'transaction_id' => $txn->id,
            'event' => $event,
            'url' => $url,
            'payload' => self::payload($txn, $event),
            'next_attempt_at' => now(),
        ]);

        DeliverWebhookJob::dispatch($delivery->id);
        return $delivery;
    }

    public static function payload(Transaction $txn, string $event): array
    {
        $status = match ($txn->status) {
            'success' => 'Credit',
            'failed', 'expired' => 'Failure',
            default => ucfirst($txn->status),
        };
        $base = [
            'type' => $txn->direction,
            'event' => $event,
            'status' => $txn->direction === 'payin' ? $status : $txn->status,
            'order_id' => $txn->merchant_order_id,
            'mbnpay_ref' => $txn->txn_ref,
            'amount' => (float) Money::toRupees($txn->amount),
            'utr' => $txn->utr,
            'message' => $txn->failure_reason ?? ($txn->status === 'success' ? 'Payment received' : null),
            'date' => $txn->updated_at?->toDateString(),
            'time' => $txn->updated_at?->format('H:i:s'),
        ];
        if ($txn->status === 'success') {
            $base['charges'] = (float) Money::toRupees($txn->charge + $txn->gst);
            $base['net_amount'] = (float) Money::toRupees($txn->net_amount);
        }
        return $base;
    }
}
