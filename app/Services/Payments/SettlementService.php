<?php

namespace App\Services\Payments;

use App\Models\BankAccount;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Approvals\ApprovalService;
use App\Services\Ledger\LedgerService;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Settlement lifecycle:
 *  request (merchant/partner/scheduler) -> pending_approval -> approved (wallet debited into
 *  "settlements in transit") -> completed (bank UTR recorded, in-transit cleared against bank).
 */
class SettlementService
{
    public function __construct(private LedgerService $ledger) {}

    public function eligibleAmount(User $user, string $wallet = 'payin_wallet'): int
    {
        $acc = $this->ledger->userAccount($user, $wallet);
        $pendingSettlements = (int) Settlement::where('user_id', $user->id)->where('wallet', $wallet)
            ->whereIn('status', ['requested', 'pending_approval'])->sum('net_amount');
        return max(0, $acc->availableBalance() - $pendingSettlements);
    }

    public function request(User $user, int $amount, ?int $bankAccountId, User $by, string $wallet = 'payin_wallet', ?string $cycle = 'manual'): Settlement
    {
        if (! $user->isActive()) {
            throw ApiError::make('ACCOUNT_RESTRICTED', 'Settlements are not allowed while the account is '.$user->status.'.', 403);
        }
        $bank = BankAccount::where('user_id', $user->id)->where('id', $bankAccountId)->where('is_verified', true)->where('status', 'active')->first();
        if (! $bank) {
            throw ApiError::make('BANK_NOT_VERIFIED', 'Settle only to a verified bank account.', 422);
        }
        if ($amount <= 0 || $amount > $this->eligibleAmount($user, $wallet)) {
            throw ApiError::make('INSUFFICIENT_BALANCE', 'Requested amount exceeds settle-able balance.', 422);
        }

        $s = Settlement::create([
            'settlement_ref' => 'MBNST'.now()->format('ymd').Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'wallet' => $wallet,
            'gross_amount' => $amount,
            'deductions' => 0,
            'net_amount' => $amount,
            'bank_account_id' => $bank->id,
            'cycle' => $cycle,
            'status' => 'pending_approval',
            'requested_by' => $by->id,
        ]);
        app(ApprovalService::class)->submit('settlement', ['settlement_id' => $s->id, 'user_id' => $user->id, 'amount' => $amount, 'bank' => $bank->bank_name.' '.$bank->masked_account_number], 'Settlement '.$s->settlement_ref, $by, $s);
        return $s;
    }

    /** Called on approval: moves funds out of the wallet into in-transit. */
    public function approve(int $settlementId, User $checker): Settlement
    {
        return DB::transaction(function () use ($settlementId, $checker) {
            $s = Settlement::whereKey($settlementId)->lockForUpdate()->firstOrFail();
            if ($s->status !== 'pending_approval') {
                throw ApiError::make('INVALID_STATE', 'Settlement is not awaiting approval.', 409);
            }
            // Dispute holds live in held_balance, so the ledger refuses to settle held funds.
            $user = User::findOrFail($s->user_id);
            $this->ledger->post('settlement:'.$s->id.':approve', 'settlement', 'Settlement '.$s->settlement_ref, [
                ['account' => $this->ledger->userAccount($user, $s->wallet), 'direction' => 'debit', 'amount' => $s->net_amount, 'narration' => 'Settlement '.$s->settlement_ref],
                ['account' => $this->ledger->platform('settlement_payable'), 'direction' => 'credit', 'amount' => $s->net_amount],
            ], ['source_type' => Settlement::class, 'source_id' => $s->id, 'created_by' => $checker->id]);
            $s->update(['status' => 'approved', 'approved_by' => $checker->id]);
            return $s;
        });
    }

    /** Finance marks the bank transfer done with UTR (until payout APIs automate this). */
    public function complete(Settlement $s, string $utr, User $by): Settlement
    {
        return DB::transaction(function () use ($s, $utr, $by) {
            $s = Settlement::whereKey($s->id)->lockForUpdate()->firstOrFail();
            if (! in_array($s->status, ['approved', 'processing'], true)) {
                throw ApiError::make('INVALID_STATE', 'Only approved settlements can be completed.', 409);
            }
            $this->ledger->post('settlement:'.$s->id.':complete', 'settlement_paid', 'Settlement paid '.$s->settlement_ref.' UTR '.$utr, [
                ['account' => $this->ledger->platform('settlement_payable'), 'direction' => 'debit', 'amount' => $s->net_amount],
                ['account' => $this->ledger->platform('bank'), 'direction' => 'credit', 'amount' => $s->net_amount],
            ], ['source_type' => Settlement::class, 'source_id' => $s->id, 'created_by' => $by->id]);
            $s->update(['status' => 'completed', 'utr' => $utr, 'completed_at' => now()]);
            return $s;
        });
    }

    public function reject(int $settlementId, ?string $remarks): void
    {
        Settlement::whereKey($settlementId)->where('status', 'pending_approval')->update(['status' => 'rejected', 'remarks' => $remarks]);
    }

    /**
     * Fail an approved settlement (bank rejected): reverse the in-transit amount back into the wallet.
     */
    public function fail(Settlement $s, string $reason, User $by): Settlement
    {
        return DB::transaction(function () use ($s, $reason, $by) {
            $s = Settlement::whereKey($s->id)->lockForUpdate()->firstOrFail();
            if ($s->status !== 'approved') {
                throw ApiError::make('INVALID_STATE', 'Only approved settlements can be failed.', 409);
            }
            $user = User::findOrFail($s->user_id);
            $this->ledger->post('settlement:'.$s->id.':reverse', 'settlement_reversal', 'Settlement failed '.$s->settlement_ref, [
                ['account' => $this->ledger->platform('settlement_payable'), 'direction' => 'debit', 'amount' => $s->net_amount],
                ['account' => $this->ledger->userAccount($user, $s->wallet), 'direction' => 'credit', 'amount' => $s->net_amount, 'narration' => 'Settlement reversed: '.$reason],
            ], ['source_type' => Settlement::class, 'source_id' => $s->id, 'created_by' => $by->id]);
            $s->update(['status' => 'failed', 'remarks' => $reason]);
            return $s;
        });
    }
}
