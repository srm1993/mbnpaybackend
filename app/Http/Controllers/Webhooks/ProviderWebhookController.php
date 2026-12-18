<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\VerifyTransactionJob;
use App\Models\ProviderAccount;
use App\Models\ProviderWebhookEvent;
use App\Models\Refund;
use App\Models\Transaction;
use App\Services\Payments\RefundService;
use App\Services\Providers\ProviderStatusResult;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;

/**
 * Inbound provider callbacks. A webhook is NEVER trusted to move money:
 *  1. signature verified with the account's credentials,
 *  2. stored idempotently by event key,
 *  3. the transaction is re-verified server-to-server (VerifyTransactionJob) before any ledger posting.
 */
class ProviderWebhookController extends Controller
{
    public function handle(Request $request, string $providerCode, int $accountId)
    {
        $account = ProviderAccount::with('provider')->findOrFail($accountId);
        abort_unless($account->provider->code === $providerCode, 404);

        $adapter = $account->adapter();
        $valid = $adapter->verifyWebhook($request);
        $parsed = $adapter->parseWebhook($request);

        try {
            $event = ProviderWebhookEvent::create([
                'provider_id' => $account->provider_id,
                'event_key' => $parsed['event_key'],
                'signature_valid' => $valid,
                'headers' => collect($request->headers->all())->only(['x-webhook-signature', 'x-webhook-timestamp', 'x-signature', 'content-type', 'user-agent'])->all(),
                'payload' => $request->getContent(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['status' => 'duplicate']); // already received; acknowledge
        }

        if (! $valid) {
            $event->update(['status' => 'ignored', 'error' => 'Invalid signature']);
            return response()->json(['status' => 'invalid_signature'], 401);
        }

        $txn = Transaction::where('txn_ref', $parsed['merchant_txn_ref'])
            ->where('provider_account_id', $account->id)->first();
        if (! $txn) {
            $event->update(['status' => 'ignored', 'error' => 'Unknown transaction']);
            return response()->json(['status' => 'ignored']);
        }
        $event->transaction_id = $txn->id;

        if ($parsed['type'] === 'refund') {
            Refund::where('transaction_id', $txn->id)->where('status', 'processing')->each(function (Refund $r) use ($adapter, $txn) {
                $res = $adapter->fetchRefundStatus($txn, $r->refund_ref);
                if ($res->status === ProviderStatusResult::SUCCESS) {
                    app(RefundService::class)->complete($r);
                }
            });
        } else {
            VerifyTransactionJob::dispatch($txn->id, 'webhook');
        }

        $event->status = 'processed';
        $event->processed_at = now();
        $event->save();
        return response()->json(['status' => 'ok']);
    }
}
