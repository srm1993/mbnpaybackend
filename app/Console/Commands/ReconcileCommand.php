<?php

namespace App\Console\Commands;

use App\Jobs\DeliverWebhookJob;
use App\Jobs\VerifyTransactionJob;
use App\Models\LedgerAccount;
use App\Models\Refund;
use App\Models\Transaction;
use App\Models\WebhookDelivery;
use App\Services\Ledger\LedgerService;
use App\Services\Payments\RefundService;
use App\Services\Providers\ProviderStatusResult;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReconcileCommand extends Command
{
    protected $signature = 'mbnpay:reconcile {--ledger : Also verify every ledger account balance against its entries}';

    protected $description = 'Re-verify pending pay-ins, finish processing refunds, retry webhooks, check ledger integrity';

    public function handle(LedgerService $ledger, RefundService $refunds): int
    {
        // 1. Pending / expired-recently pay-ins: ask the provider again.
        $pending = Transaction::where('direction', 'payin')
            ->whereIn('status', ['created', 'pending', 'expired'])
            ->where('created_at', '>=', now()->subDays(2))
            ->where('updated_at', '<=', now()->subMinute())
            ->pluck('id');
        $pending->each(fn ($id) => VerifyTransactionJob::dispatch($id, 'reconciliation'));
        $this->info("Queued {$pending->count()} pay-ins for verification");

        // 2. Refunds stuck in processing.
        Refund::with('transaction.providerAccount.provider')->where('status', 'processing')->each(function (Refund $r) use ($refunds) {
            $res = $r->transaction->providerAccount->adapter()->fetchRefundStatus($r->transaction, $r->refund_ref);
            if ($res->status === ProviderStatusResult::SUCCESS) {
                $refunds->complete($r);
            } elseif ($res->status === ProviderStatusResult::FAILED) {
                $refunds->failProcessing($r, $res->message ?? 'Provider reported refund failure');
            }
        });

        // 3. Webhook retries that are due.
        WebhookDelivery::where('status', 'pending')->where('next_attempt_at', '<=', now())->pluck('id')
            ->each(fn ($id) => DeliverWebhookJob::dispatch($id));

        // 4. Ledger integrity.
        if ($this->option('ledger')) {
            $bad = 0;
            LedgerAccount::query()->each(function (LedgerAccount $a) use ($ledger, &$bad) {
                $check = $ledger->verifyAccount($a);
                if (! $check['ok']) {
                    $bad++;
                    Log::critical('Ledger mismatch', ['account' => $a->code] + $check);
                    $this->error("MISMATCH {$a->code}: stored {$check['stored']} computed {$check['computed']}");
                }
            });
            $this->info($bad ? "{$bad} ledger accounts out of balance" : 'Ledger OK');
        }
        return self::SUCCESS;
    }
}
