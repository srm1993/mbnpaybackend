<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Services\Ledger\LedgerService;
use App\Services\Payments\PayinService;
use App\Support\ApiError;
use App\Support\Money;
use App\Support\TransactionFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Merchant (and partner own-business) dashboard: overview, transactions, payment requests, wallets.
 * Every query is scoped to the signed-in user - a merchant can never see another merchant's data.
 */
class PortalController extends Controller
{
    public function dashboard(Request $request, LedgerService $ledger)
    {
        $u = $request->user();
        $today = Transaction::where('user_id', $u->id)->where('created_at', '>=', now()->startOfDay());
        $agg = fn ($status) => (int) (clone $today)->whereIn('status', (array) $status)->sum('amount');

        $series = Transaction::where('user_id', $u->id)->where('status', 'success')
            ->where('created_at', '>=', now()->subDays(6)->startOfDay())
            ->select(DB::raw('DATE(created_at) d'), DB::raw('SUM(amount) amount'))->groupBy('d')->orderBy('d')->get();

        $services = $u->services()->with('service:id,code,name,direction')->where('status', 'active')->get()
            ->filter(fn ($s) => $s->service->is_active ?? true)->values();

        return $this->ok([
            'wallets' => [
                'payin_wallet' => $this->walletView($ledger->userAccount($u, 'payin_wallet')),
                'main_wallet' => $this->walletView($ledger->userAccount($u, 'main_wallet')),
            ],
            'today' => [
                'success' => $agg(['success', 'partially_refunded', 'refunded']),
                'pending' => $agg(['created', 'pending', 'under_review']),
                'failed' => $agg(['failed', 'expired']),
                'refunded' => (int) (clone $today)->sum('refunded_amount'),
                'count' => (clone $today)->count(),
            ],
            'series' => $series,
            'services' => $services,
            'account' => $u->only(['status', 'kyc_status']),
        ]);
    }

    public function transactions(Request $request)
    {
        $q = Transaction::where('user_id', $request->user()->id)->with('service:id,name,code')
            ->select(['id', 'txn_ref', 'merchant_order_id', 'direction', 'service_id', 'amount', 'charge', 'gst', 'net_amount', 'status', 'utr', 'customer', 'failure_reason', 'refunded_amount', 'channel', 'created_at', 'updated_at']);
        TransactionFilters::apply($q, $request->merge(['user_id' => null]));
        return $this->paged($q, $request);
    }

    public function transaction(Request $request, string $ref)
    {
        $t = Transaction::where('user_id', $request->user()->id)->where(fn ($q) => $q->where('txn_ref', $ref)->orWhere('merchant_order_id', $ref))
            ->with('service:id,name', 'histories:id,transaction_id,to_status,note,created_at', 'refunds')->firstOrFail();
        $t->makeHidden(['provider_account_id', 'provider_order_id', 'provider_payment_id', 'provider_cost', 'platform_revenue', 'partner_commission', 'pricing_snapshot', 'meta', 'partner_id']);
        return $this->ok($t);
    }

    public function export(Request $request)
    {
        $q = Transaction::where('user_id', $request->user()->id);
        TransactionFilters::apply($q, $request->merge(['user_id' => null]));
        return $this->csv('mbnpay-transactions.csv', ['MBNPAY Ref', 'Order ID', 'Amount', 'Charges', 'Net', 'Status', 'UTR', 'Date'], $q->reorder(),
            fn ($t) => [$t->txn_ref, $t->merchant_order_id, Money::toRupees($t->amount), Money::toRupees($t->charge + $t->gst), Money::toRupees($t->net_amount), $t->status, $t->utr, $t->created_at]);
    }

    /** Create a payment request (link / QR) from the dashboard - same controls as the API. */
    public function createPayment(Request $request, PayinService $payins)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:1',
            'name' => 'required|string|max:100',
            'mobile' => 'required|digits:10',
            'email' => 'required|email',
            'service' => 'required|in:upi_intent,dynamic_qr,payment_link',
            'order_id' => 'nullable|string|max:50|regex:/^[A-Za-z0-9_\-]+$/',
        ]);
        $data['order_id'] ??= 'DASH'.now()->format('ymdHis').Str::upper(Str::random(4));
        $data['amount_paise'] = Money::toPaise((string) $data['amount']);
        $txn = $payins->create($request->user(), $data, null, 'dashboard', $request->ip());
        return $this->ok($txn->only(['txn_ref', 'merchant_order_id', 'amount', 'payment_url', 'qr_payload', 'status', 'expires_at']) + ['hosted_url' => route('hosted.pay', $txn->txn_ref)], 'Payment request created', 201);
    }

    public function wallets(Request $request, LedgerService $ledger)
    {
        $u = $request->user();
        $purposes = $u->isPartner() ? ['payin_wallet', 'main_wallet', 'commission_wallet'] : ['payin_wallet', 'main_wallet'];
        return $this->ok(collect($purposes)->mapWithKeys(fn ($p) => [$p => $this->walletView($ledger->userAccount($u, $p))]));
    }

    public function ledger(Request $request, LedgerService $ledger)
    {
        $purpose = $request->input('wallet', 'payin_wallet');
        if (! in_array($purpose, ['payin_wallet', 'main_wallet', 'commission_wallet'], true)) {
            throw ApiError::make('VALIDATION_FAILED', 'Unknown wallet.', 422);
        }
        $acc = $ledger->userAccount($request->user(), $purpose);
        $from = $request->input('from', now()->subDays(7)->toDateString()).' 00:00:00';
        $to = $request->input('to', now()->toDateString()).' 23:59:59';
        $q = $acc->entries()->with('journal:id,journal_ref,event,transaction_id')->whereBetween('created_at', [$from, $to])->orderByDesc('id');
        return response()->json($this->paged($q, $request)->toArray() + ['wallet' => $this->walletView($acc)]);
    }

    private function walletView($acc): array
    {
        return ['balance' => (int) $acc->balance, 'held' => (int) $acc->held_balance, 'available' => $acc->availableBalance()];
    }
}
