<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Services\Security\RequestSigner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Throwable;

class DeliverWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1; // retries are scheduled by us (see backoff below), not by the queue

    public function __construct(public int $deliveryId) {}

    public function handle(): void
    {
        $d = WebhookDelivery::with('user')->find($this->deliveryId);
        if (! $d || $d->status === 'delivered') {
            return;
        }
        $cred = $d->user->apiCredentials()->where('status', 'active')->latest()->first();
        $secret = (string) $cred?->webhook_secret;

        $body = json_encode($d->payload, JSON_UNESCAPED_SLASHES);
        $ts = (string) time();
        $d->attempts++;

        try {
            $res = Http::timeout(10)->withHeaders([
                'Content-Type' => 'application/json',
                'User-Agent' => 'MBNPay-Webhooks/1.0',
                'X-Webhook-Id' => $d->event_id,
                'X-Webhook-Event' => $d->event,
                'X-Webhook-Timestamp' => $ts,
                'X-Webhook-Signature' => 'sha256='.RequestSigner::sign($secret, $ts, $body),
                'X-Api-Version' => 'v1',
            ])->withBody($body, 'application/json')->post($d->url);

            $d->last_status_code = $res->status();
            $d->last_response = mb_substr($res->body(), 0, 2000);
            if ($res->successful()) {
                $d->status = 'delivered';
                $d->delivered_at = now();
                $d->next_attempt_at = null;
                $d->save();
                return;
            }
        } catch (Throwable $e) {
            $d->last_response = mb_substr($e->getMessage(), 0, 2000);
        }

        $schedule = config('mbnpay.webhook_retry_backoff');
        if ($d->attempts > count($schedule)) {
            $d->status = 'failed';
            $d->next_attempt_at = null;
        } else {
            $d->next_attempt_at = now()->addSeconds($schedule[$d->attempts - 1]);
        }
        $d->save();
    }
}
