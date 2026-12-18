<?php

namespace App\Jobs;

use App\Models\Transaction;
use App\Services\Payments\PayinService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class VerifyTransactionJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;
    public array $backoff = [10, 30, 90];
    public int $uniqueFor = 30;

    public function __construct(public int $transactionId, public string $source = 'webhook') {}

    public function uniqueId(): string
    {
        return (string) $this->transactionId;
    }

    public function handle(PayinService $payins): void
    {
        $txn = Transaction::with('providerAccount.provider')->find($this->transactionId);
        if ($txn && $txn->direction === 'payin') {
            $payins->verify($txn, $this->source);
        }
    }
}
