<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Dispute;
use App\Models\Transaction;
use App\Services\Approvals\ApprovalService;
use App\Services\Security\AuditLogger;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DisputeController extends Controller
{
    public function index(Request $request)
    {
        $q = Dispute::with('transaction:id,txn_ref,merchant_order_id,amount,provider_account_id,created_at', 'user:id,name,user_code', 'assignee:id,name')->orderByDesc('id');
        foreach (['status', 'type', 'user_id'] as $f) {
            if ($request->filled($f)) {
                $q->where($f, $request->input($f));
            }
        }
        if ($request->boolean('open')) {
            $q->whereNotIn('status', ['resolved_merchant', 'resolved_customer', 'closed']);
        }
        return response()->json($this->paged($q, $request)->toArray() + [
            'summary' => ['count' => (clone $q)->reorder()->count(), 'amount' => (int) (clone $q)->reorder()->sum('amount')],
        ]);
    }

    /** Admin raises a dispute (e.g. chargeback received from provider) by MBNPAY ref or order id. */
    public function store(Request $request)
    {
        $data = $request->validate(['ref' => 'required|string', 'type' => 'required|in:chargeback,not_credited,duplicate,other', 'reason' => 'required|string|max:200', 'amount' => 'nullable|integer|min:1']);
        $txn = Transaction::where('txn_ref', $data['ref'])->orWhere('merchant_order_id', $data['ref'])->first();
        if (! $txn) {
            throw ApiError::make('ORDER_NOT_FOUND', 'No transaction found for that reference.', 404);
        }
        $d = Dispute::create([
            'ticket_no' => 'DSP'.now()->format('ymd').Str::upper(Str::random(6)),
            'transaction_id' => $txn->id,
            'user_id' => $txn->user_id,
            'type' => $data['type'],
            'amount' => $data['amount'] ?? $txn->amount,
            'reason' => $data['reason'],
            'status' => 'open',
        ]);
        return $this->ok($d, 'Dispute raised', 201);
    }

    public function show(Dispute $dispute)
    {
        return $this->ok($dispute->load('transaction', 'user:id,name,user_code,email', 'messages.user:id,name,type', 'assignee:id,name'));
    }

    public function update(Request $request, Dispute $dispute, AuditLogger $audit, ApprovalService $approvals)
    {
        $data = $request->validate([
            'status' => 'sometimes|in:open,under_review,awaiting_info,resolved_merchant,resolved_customer,closed',
            'assigned_to' => 'sometimes|nullable|exists:users,id',
            'resolution' => 'nullable|string|max:2000',
            'hold_funds' => 'sometimes|boolean',
        ]);
        $before = $dispute->only(['status', 'assigned_to', 'funds_held']);

        // Holding / releasing funds goes through maker-checker like any balance hold.
        if (array_key_exists('hold_funds', $data) && $data['hold_funds'] !== $dispute->funds_held) {
            $approvals->submit('balance_hold', [
                'user_id' => $dispute->user_id, 'wallet' => 'payin_wallet',
                'mode' => $data['hold_funds'] ? 'hold' : 'release', 'amount' => $dispute->amount, 'dispute' => $dispute->ticket_no,
            ], 'Dispute '.$dispute->ticket_no, $request->user(), $dispute);
            $dispute->funds_held = $data['hold_funds'];
        }
        $dispute->fill(collect($data)->except('hold_funds')->all());
        if (in_array($dispute->status, ['resolved_merchant', 'resolved_customer', 'closed'], true) && ! $dispute->resolved_at) {
            $dispute->resolved_at = now();
        }
        $dispute->save();
        $audit->log('dispute.updated', $dispute, $before, $data);
        return $this->ok($dispute);
    }

    public function message(Request $request, Dispute $dispute)
    {
        $data = $request->validate(['message' => 'required|string|max:4000']);
        return $this->ok($dispute->messages()->create(['user_id' => $request->user()->id, 'message' => $data['message']]), 'Sent', 201);
    }
}
