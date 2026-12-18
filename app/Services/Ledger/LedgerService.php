<?php

namespace App\Services\Ledger;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerJournal;
use App\Models\ProviderAccount;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Double-entry ledger. The ONLY way balances change.
 *
 * - Every journal must balance (sum debits == sum credits).
 * - Every journal carries an idempotency key; posting the same key twice is a no-op that returns the
 *   original journal, which makes webhook / reconciliation races harmless.
 * - Accounts are row-locked (SELECT ... FOR UPDATE) in id order to avoid deadlocks.
 * - Accounts that do not allow negative balances reject a posting that would take them below zero.
 */
class LedgerService
{
    // ---- Account resolution ---------------------------------------------------------------

    public function userAccount(User $user, string $purpose): LedgerAccount
    {
        $names = [
            'payin_wallet' => 'Pay-in wallet',
            'main_wallet' => 'Main (payout) wallet',
            'commission_wallet' => 'Commission wallet',
        ];
        return LedgerAccount::firstOrCreate(
            ['code' => "user:{$user->id}:{$purpose}"],
            ['name' => ($names[$purpose] ?? $purpose).' - '.$user->name, 'type' => 'liability', 'purpose' => $purpose, 'user_id' => $user->id]
        );
    }

    public function providerClearing(ProviderAccount $account): LedgerAccount
    {
        return LedgerAccount::firstOrCreate(
            ['code' => "provider:{$account->id}:clearing"],
            ['name' => 'Provider clearing - '.$account->label, 'type' => 'asset', 'purpose' => 'provider_clearing', 'provider_account_id' => $account->id, 'allow_negative' => true]
        );
    }

    public function platform(string $purpose): LedgerAccount
    {
        $map = [
            'revenue' => ['Platform revenue', 'income', false],
            'provider_cost' => ['Provider cost', 'expense', false],
            'gst_payable' => ['GST payable', 'liability', false],
            'settlement_payable' => ['Settlements in transit', 'liability', false],
            'bank' => ['Platform settlement bank', 'asset', true],
            'adjustments' => ['Manual adjustments', 'expense', true],
            'suspense' => ['Suspense', 'liability', true],
        ];
        [$name, $type, $neg] = $map[$purpose] ?? throw new \InvalidArgumentException("Unknown platform account {$purpose}");
        return LedgerAccount::firstOrCreate(
            ['code' => "platform:{$purpose}"],
            ['name' => $name, 'type' => $type, 'purpose' => $purpose, 'allow_negative' => $neg]
        );
    }

    // ---- Posting ---------------------------------------------------------------------------

    /**
     * @param array<int, array{account: LedgerAccount, direction: 'debit'|'credit', amount: int, narration?: string}> $lines
     */
    public function post(string $idempotencyKey, string $event, string $description, array $lines, array $context = []): LedgerJournal
    {
        $lines = array_values(array_filter($lines, fn ($l) => (int) $l['amount'] !== 0));

        $debits = array_sum(array_map(fn ($l) => $l['direction'] === 'debit' ? (int) $l['amount'] : 0, $lines));
        $credits = array_sum(array_map(fn ($l) => $l['direction'] === 'credit' ? (int) $l['amount'] : 0, $lines));
        if ($debits !== $credits || $debits === 0) {
            throw new \LogicException("Unbalanced journal {$event}: debits {$debits} != credits {$credits}");
        }
        foreach ($lines as $l) {
            if ((int) $l['amount'] < 0) {
                throw new \LogicException('Ledger amounts must be positive; use direction instead.');
            }
        }

        return DB::transaction(function () use ($idempotencyKey, $event, $description, $lines, $context) {
            if ($existing = LedgerJournal::where('idempotency_key', $idempotencyKey)->first()) {
                return $existing;
            }

            $ids = collect($lines)->map(fn ($l) => $l['account']->id)->unique()->sort()->values();
            $locked = LedgerAccount::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $journal = LedgerJournal::create([
                'journal_ref' => 'JRN'.now()->format('ymdHis').Str::upper(Str::random(6)),
                'idempotency_key' => $idempotencyKey,
                'event' => $event,
                'description' => $description,
                'transaction_id' => $context['transaction_id'] ?? null,
                'source_type' => $context['source_type'] ?? null,
                'source_id' => $context['source_id'] ?? null,
                'created_by' => $context['created_by'] ?? null,
            ]);

            foreach ($lines as $l) {
                /** @var LedgerAccount $acc */
                $acc = $locked[$l['account']->id];
                $amount = (int) $l['amount'];
                $increase = ($l['direction'] === 'debit') === $acc->isDebitNormal();
                $opening = (int) $acc->balance;
                $closing = $increase ? $opening + $amount : $opening - $amount;

                if (! $acc->allow_negative && $closing - (int) $acc->held_balance < 0 && ! $increase) {
                    throw ApiError::make('INSUFFICIENT_BALANCE', "Insufficient balance in {$acc->name}.", 422, [
                        'available' => $acc->availableBalance(),
                        'required' => $amount,
                    ]);
                }

                $acc->balance = $closing;
                $acc->save();

                LedgerEntry::create([
                    'journal_id' => $journal->id,
                    'ledger_account_id' => $acc->id,
                    'direction' => $l['direction'],
                    'amount' => $amount,
                    'opening_balance' => $opening,
                    'closing_balance' => $closing,
                    'narration' => $l['narration'] ?? $description,
                ]);
            }

            return $journal;
        });
    }

    /** Reserve funds (e.g. dispute hold or payout in flight). Does not move money, reduces available. */
    public function hold(LedgerAccount $account, int $amount): void
    {
        DB::transaction(function () use ($account, $amount) {
            $acc = LedgerAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            if ($acc->availableBalance() < $amount) {
                throw ApiError::make('INSUFFICIENT_BALANCE', 'Not enough available balance to hold.', 422);
            }
            $acc->held_balance += $amount;
            $acc->save();
        });
    }

    public function release(LedgerAccount $account, int $amount): void
    {
        DB::transaction(function () use ($account, $amount) {
            $acc = LedgerAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $acc->held_balance = max(0, $acc->held_balance - $amount);
            $acc->save();
        });
    }

    /** Integrity check used by reconciliation: stored balance must equal sum of its entries. */
    public function verifyAccount(LedgerAccount $account): array
    {
        $debits = (int) LedgerEntry::where('ledger_account_id', $account->id)->where('direction', 'debit')->sum('amount');
        $credits = (int) LedgerEntry::where('ledger_account_id', $account->id)->where('direction', 'credit')->sum('amount');
        $computed = $account->isDebitNormal() ? $debits - $credits : $credits - $debits;
        return ['stored' => (int) $account->balance, 'computed' => $computed, 'ok' => $computed === (int) $account->balance];
    }
}
