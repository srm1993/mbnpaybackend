<?php

namespace App\Services\Payments;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\Ledger\LedgerService;

/**
 * Manual credits / debits / holds. Always via an approved ApprovalRequest and always as ledger journals
 * against the "Manual adjustments" account - balances are never edited directly.
 */
class WalletAdjustmentService
{
    public function __construct(private LedgerService $ledger) {}

    /** payload: user_id, wallet (payin_wallet|main_wallet|commission_wallet), type (credit|debit), amount (paise), reference */
    public function execute(array $p, User $checker, ApprovalRequest $req): void
    {
        $user = User::findOrFail($p['user_id']);
        $wallet = $this->ledger->userAccount($user, $p['wallet']);
        $adj = $this->ledger->platform('adjustments');
        $isCredit = $p['type'] === 'credit';

        $this->ledger->post(
            'approval:'.$req->id,
            'adjustment_'.$p['type'],
            ucfirst($p['type']).' adjustment '.$p['reference'].': '.$req->reason,
            [
                ['account' => $wallet, 'direction' => $isCredit ? 'credit' : 'debit', 'amount' => (int) $p['amount']],
                ['account' => $adj, 'direction' => $isCredit ? 'debit' : 'credit', 'amount' => (int) $p['amount']],
            ],
            ['source_type' => ApprovalRequest::class, 'source_id' => $req->id, 'created_by' => $checker->id]
        );
    }

    /** payload: user_id, wallet, mode (hold|release), amount */
    public function executeHold(array $p, User $checker, ApprovalRequest $req): void
    {
        $wallet = $this->ledger->userAccount(User::findOrFail($p['user_id']), $p['wallet']);
        $p['mode'] === 'hold'
            ? $this->ledger->hold($wallet, (int) $p['amount'])
            : $this->ledger->release($wallet, (int) $p['amount']);
    }
}
