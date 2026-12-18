<?php

namespace App\Services\Payments;

use App\Models\Refund;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Approvals\ApprovalService;
use App\Services\Ledger\LedgerService;
use App\Services\Providers\ProviderStatusResult;
use App\Support\ApiError;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RefundService
{
    public function __construct(private LedgerService $ledger) {}

    /** Merchant or admin requests a refund; it then waits for maker-checker approval. */
    public function request(Transaction $txn, int $amount, string $reason, User $by): Refund
    {
        return DB::transaction(function () use ($txn, $amount, $reason, $by) {
            $locked = Transaction::whereKey($txn->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['success', 'partially_refunded'], true)) {
                throw ApiError::make('NOT_REFUNDABLE', 'Only successful transactions can be refunded.', 422);
            }
            // Count in-flight refunds too, so two concurrent requests cannot exceed the amount.
            $inFlight = (int) Refund::where('transaction_id', $locked->id)->whereIn('status', ['requested', 'pending_approval', 'approved', 'processing'])->sum('amount');
            if ($amount <= 0 || $amount + $inFlight > $locked->refundableAmount()) {
                throw ApiError::make('REFUND_EXCEEDS_BALANCE', 'Refund exceeds the refundable amount of ₹'.Money::toRupees($locked->refundableAmount() - $inFlight).'.', 422);
            }

            $refund = Refund::create([
                'refund_ref' => 'MBNRF'.now()->format('ymd').Str::upper(Str::random(8)),
                'transaction_id' => $locked->id,
                'user_id' => $locked->user_id,
                'amount' => $amount,
                'reason' => $reason,
                'status' => 'pending_approval',
                'requested_by' => $by->id,
            ]);
            app(ApprovalService::class)->submit('refund', ['refund_id' => $refund->id, 'txn_ref' => $locked->txn_ref, 'amount' => $amount], $reason, $by, $refund);
            return $refund;
        });
    }

    public function reject(int $refundId, ?string $remarks): void
    {
        Refund::whereKey($refundId)->update(['status' => 'rejected', 'error' => $remarks]);
    }

    /** Executed by ApprovalService once a checker approves. */
    public function approveAndProcess(int $refundId, User $checker): Refund
    {
        $refund = Refund::with('transaction.providerAccount.provider', 'transaction.user', 'transaction.partner')->findOrFail($refundId);
        if ($refund->status !== 'pending_approval') {
            throw ApiError::make('INVALID_STATE', 'Refund is not awaiting approval.', 409);
        }
        $txn = $refund->transaction;

        // 1. Reserve merchant funds first: debit the wallet into refund suspense (fails if balance too low).
        $reversal = $this->reversalBreakdown($txn, $refund->amount);
        $wallet = $this->ledger->userAccount($txn->user, 'payin_wallet');
        $suspense = $this->ledger->platform('suspense');
        $this->ledger->post('refund:'.$refund->id.':reserve', 'refund_reserve', 'Refund reserve '.$refund->refund_ref, [
            ['account' => $wallet, 'direction' => 'debit', 'amount' => $reversal['merchant_debit'], 'narration' => 'Refund '.$refund->refund_ref.' of '.$txn->txn_ref],
            ['account' => $suspense, 'direction' => 'credit', 'amount' => $reversal['merchant_debit']],
        ], ['transaction_id' => $txn->id, 'created_by' => $checker->id]);

        $refund->update(['status' => 'processing', 'approved_by' => $checker->id, 'reversal' => $reversal]);

        // 2. Refund through the ORIGINAL provider.
        $result = $txn->providerAccount->adapter()->refund($txn, $refund->amount, $refund->refund_ref, $refund->reason);
        $refund->provider_refund_id = $result->providerPaymentId;

        if ($result->status === ProviderStatusResult::FAILED) {
            $refund->save();
            return $this->failProcessing($refund, (string) $result->message);
        }

        if ($result->status === ProviderStatusResult::SUCCESS) {
            $this->complete($refund);
        } else {
            $refund->save(); // stays processing; reconciliation completes it
        }
        return $refund;
    }

    /** Provider rejected the refund: give the reserved money back to the merchant. */
    public function failProcessing(Refund $refund, string $message): Refund
    {
        $refund->loadMissing('transaction.user');
        $amount = (int) $refund->reversal['merchant_debit'];
        $this->ledger->post('refund:'.$refund->id.':release', 'refund_release', 'Refund failed '.$refund->refund_ref, [
            ['account' => $this->ledger->platform('suspense'), 'direction' => 'debit', 'amount' => $amount],
            ['account' => $this->ledger->userAccount($refund->transaction->user, 'payin_wallet'), 'direction' => 'credit', 'amount' => $amount, 'narration' => 'Refund failed, reversed'],
        ], ['transaction_id' => $refund->transaction_id]);
        $refund->update(['status' => 'failed', 'error' => $message]);
        return $refund;
    }

    /** Moves money from suspense to the provider and reverses charges/commission per policy. */
    public function complete(Refund $refund): void
    {
        DB::transaction(function () use ($refund) {
            $refund = Refund::whereKey($refund->id)->lockForUpdate()->first();
            if ($refund->status === 'completed') {
                return;
            }
            $txn = Transaction::whereKey($refund->transaction_id)->lockForUpdate()->first();
            $txn->loadMissing('providerAccount', 'partner');
            $r = $refund->reversal;

            $lines = [
                ['account' => $this->ledger->platform('suspense'), 'direction' => 'debit', 'amount' => $r['merchant_debit']],
                ['account' => $this->ledger->providerClearing($txn->providerAccount), 'direction' => 'credit', 'amount' => $refund->amount, 'narration' => 'Refund to customer '.$refund->refund_ref],
            ];
            // merchant_debit = amount - charge_reversed - gst_reversed; the platform funds the difference
            if ($r['charge_reversed'] > 0) {
                $lines[] = ['account' => $this->ledger->platform('revenue'), 'direction' => 'debit', 'amount' => $r['charge_reversed'] - $r['commission_reversed']];
                $lines[] = ['account' => $this->ledger->platform('gst_payable'), 'direction' => 'debit', 'amount' => $r['gst_reversed']];
            }
            if ($r['commission_reversed'] > 0 && $txn->partner) {
                $lines[] = ['account' => $this->ledger->userAccount($txn->partner, 'commission_wallet'), 'direction' => 'debit', 'amount' => $r['commission_reversed'], 'narration' => 'Commission reversal '.$refund->refund_ref];
                if ($r['charge_reversed'] === 0) {
                    // Commission comes back to platform revenue when charges are retained.
                    $lines[] = ['account' => $this->ledger->platform('revenue'), 'direction' => 'credit', 'amount' => $r['commission_reversed']];
                }
            }
            $this->ledger->post('refund:'.$refund->id.':complete', 'refund', 'Refund '.$refund->refund_ref, $lines, ['transaction_id' => $txn->id]);

            $txn->refunded_amount += $refund->amount;
            $txn->moveTo($txn->refunded_amount >= $txn->amount ? 'refunded' : 'partially_refunded', 'refund', 'Refund '.$refund->refund_ref);
            $refund->update(['status' => 'completed', 'completed_at' => now()]);
        });
    }

    public function reversalBreakdown(Transaction $txn, int $amount): array
    {
        $ratio = $txn->amount > 0 ? $amount / $txn->amount : 0;
        $charge = config('mbnpay.refund.reverse_charges') ? (int) round($txn->charge * $ratio) : 0;
        $gst = config('mbnpay.refund.reverse_charges') ? (int) round($txn->gst * $ratio) : 0;
        $commission = config('mbnpay.refund.reverse_commission') ? (int) round($txn->partner_commission * $ratio) : 0;
        return [
            'refund_amount' => $amount,
            'charge_reversed' => $charge,
            'gst_reversed' => $gst,
            'commission_reversed' => $commission,
            'merchant_debit' => $amount - $charge - $gst,
        ];
    }
}
