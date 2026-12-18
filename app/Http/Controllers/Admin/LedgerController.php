<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Services\Approvals\ApprovalService;
use App\Services\Ledger\LedgerService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LedgerController extends Controller
{
    public function accounts(Request $request)
    {
        $q = LedgerAccount::with('user:id,name,user_code,type')->orderBy('code');
        if ($request->filled('purpose')) {
            $q->where('purpose', $request->purpose);
        }
        if ($request->filled('user_id')) {
            $q->where('user_id', $request->user_id);
        }
        return $this->paged($q, $request);
    }

    /** Account statement with opening / closing balance for a date range. */
    public function statement(Request $request, LedgerAccount $account)
    {
        $from = $request->input('from', now()->subDays(7)->toDateString()).' 00:00:00';
        $to = $request->input('to', now()->toDateString()).' 23:59:59';
        $q = LedgerEntry::with('journal:id,journal_ref,event,description,transaction_id')
            ->where('ledger_account_id', $account->id)->whereBetween('created_at', [$from, $to])->orderBy('id');

        $first = (clone $q)->first();
        $last = (clone $q)->reorder()->orderByDesc('id')->first();
        $opening = $first?->opening_balance ?? (int) (LedgerEntry::where('ledger_account_id', $account->id)->where('created_at', '<', $from)->orderByDesc('id')->value('closing_balance') ?? 0);

        return response()->json($this->paged($q, $request)->toArray() + [
            'account' => $account,
            'opening_balance' => $opening,
            'closing_balance' => $last?->closing_balance ?? $opening,
            'integrity' => app(LedgerService::class)->verifyAccount($account),
        ]);
    }

    /** "Income report" style per-user summary for a period. */
    public function userSummary(Request $request)
    {
        $from = $request->input('from', now()->toDateString()).' 00:00:00';
        $to = $request->input('to', now()->toDateString()).' 23:59:59';
        $purpose = $request->input('purpose', 'payin_wallet');

        $rows = DB::table('ledger_accounts as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('ledger_entries as e', fn ($j) => $j->on('e.ledger_account_id', '=', 'a.id')->whereBetween('e.created_at', [$from, $to]))
            ->where('a.purpose', $purpose)
            ->groupBy('a.id', 'u.user_code', 'u.name', 'a.balance', 'a.held_balance')
            ->selectRaw("a.id, u.user_code, u.name, a.balance closing_balance, a.held_balance,
                COALESCE(SUM(CASE WHEN e.direction='credit' THEN e.amount END),0) credits,
                COALESCE(SUM(CASE WHEN e.direction='debit' THEN e.amount END),0) debits")
            ->orderBy('u.user_code')->get();

        return $this->ok($rows);
    }

    /** Maker: request a credit/debit adjustment (executes only after a checker approves). */
    public function requestAdjustment(Request $request, ApprovalService $approvals)
    {
        $data = $request->validate([
            'user_id' => ['required', Rule::exists('users', 'id')->whereIn('type', ['merchant', 'partner'])],
            'wallet' => 'required|in:payin_wallet,main_wallet,commission_wallet',
            'type' => 'required|in:credit,debit',
            'amount' => 'required|numeric|min:0.01',
            'reference' => 'required|string|max:60',
            'reason' => 'required|string|min:10|max:500',
        ]);
        $user = User::findOrFail($data['user_id']);
        $payload = ['user_id' => $user->id, 'user' => $user->user_code.' '.$user->name, 'wallet' => $data['wallet'], 'type' => $data['type'], 'amount' => Money::toPaise((string) $data['amount']), 'reference' => $data['reference']];
        $req = $approvals->submit('wallet_adjustment', $payload, $data['reason'], $request->user(), $user);
        return $this->ok($req, 'Adjustment submitted for approval', 201);
    }

    public function requestHold(Request $request, ApprovalService $approvals)
    {
        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'wallet' => 'required|in:payin_wallet,main_wallet,commission_wallet',
            'mode' => 'required|in:hold,release',
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'required|string|min:10',
        ]);
        $user = User::findOrFail($data['user_id']);
        $req = $approvals->submit('balance_hold', ['user_id' => $user->id, 'user' => $user->user_code.' '.$user->name, 'wallet' => $data['wallet'], 'mode' => $data['mode'], 'amount' => Money::toPaise((string) $data['amount'])], $data['reason'], $request->user(), $user);
        return $this->ok($req, 'Submitted for approval', 201);
    }
}
