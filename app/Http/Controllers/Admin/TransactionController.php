<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LedgerEntry;
use App\Models\Transaction;
use App\Services\Payments\PayinService;
use App\Services\Payments\WebhookDispatcher;
use App\Services\Security\AuditLogger;
use App\Support\Money;
use App\Support\TransactionFilters;
use Illuminate\Http\Request;

class TransactionController extends Controller
{
    public function index(Request $request)
    {
        $q = Transaction::with('user:id,name,user_code', 'service:id,name,code', 'providerAccount:id,label');
        TransactionFilters::apply($q, $request);
        $summary = (clone $q)->reorder()->selectRaw("COUNT(*) count, COALESCE(SUM(amount),0) amount, COALESCE(SUM(CASE WHEN status='success' THEN amount ELSE 0 END),0) success_amount, COALESCE(SUM(charge+gst),0) charges")->first();
        return response()->json($this->paged($q, $request)->toArray() + ['summary' => $summary]);
    }

    public function show(Transaction $transaction)
    {
        $transaction->load('user:id,name,user_code,email,mobile', 'partner:id,name,user_code', 'service', 'providerAccount.provider:id,name', 'histories', 'refunds');
        $ledger = LedgerEntry::with('account:id,code,name', 'journal:id,journal_ref,event,description')
            ->whereHas('journal', fn ($j) => $j->where('transaction_id', $transaction->id))->orderBy('id')->get();
        return $this->ok(['transaction' => $transaction, 'ledger' => $ledger, 'webhooks' => \App\Models\WebhookDelivery::where('transaction_id', $transaction->id)->get()]);
    }

    /** Re-check with the original provider. Admin source may resolve under_review items. */
    public function verify(Transaction $transaction, PayinService $payins, AuditLogger $audit)
    {
        $before = $transaction->status;
        $t = $payins->verify($transaction->load('providerAccount.provider'), 'admin', auth()->id());
        $audit->log('transaction.verified', $t, ['status' => $before], ['status' => $t->status]);
        return $this->ok($t);
    }

    public function resendWebhook(Transaction $transaction, WebhookDispatcher $webhooks)
    {
        $event = $transaction->direction.'.'.($transaction->status === 'success' ? 'success' : 'failed');
        $d = $webhooks->dispatch($transaction->load('user'), $event);
        return $this->ok($d, $d ? 'Webhook queued' : 'Merchant has no webhook URL configured');
    }

    public function export(Request $request)
    {
        $q = Transaction::with('user:id,name,user_code', 'service:id,name', 'providerAccount:id,label');
        TransactionFilters::apply($q, $request);
        return $this->csv('transactions-'.now()->format('Ymd-His').'.csv',
            ['MBNPAY Ref', 'Order ID', 'User', 'Service', 'Provider', 'Amount', 'Charge', 'GST', 'Commission', 'Net', 'Status', 'UTR', 'Created'],
            $q->reorder(),
            fn (Transaction $t) => [$t->txn_ref, $t->merchant_order_id, $t->user?->user_code.' '.$t->user?->name, $t->service?->name, $t->providerAccount?->label,
                Money::toRupees($t->amount), Money::toRupees($t->charge), Money::toRupees($t->gst), Money::toRupees($t->partner_commission), Money::toRupees($t->net_amount), $t->status, $t->utr, $t->created_at]
        );
    }
}
