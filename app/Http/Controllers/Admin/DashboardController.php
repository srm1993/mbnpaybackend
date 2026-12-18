<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\Dispute;
use App\Models\LedgerAccount;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $from = $request->input('from', now()->toDateString()).' 00:00:00';
        $to = $request->input('to', now()->toDateString()).' 23:59:59';
        $base = Transaction::where('direction', 'payin')->whereBetween('created_at', [$from, $to]);

        $byStatus = (clone $base)->select('status', DB::raw('COUNT(*) c'), DB::raw('SUM(amount) a'))->groupBy('status')->get()->keyBy('status');
        $success = $byStatus['success'] ?? null;
        $total = $byStatus->sum('c');

        $byProvider = (clone $base)->where('status', 'success')
            ->join('provider_accounts', 'provider_accounts.id', '=', 'transactions.provider_account_id')
            ->select('provider_accounts.label', DB::raw('SUM(transactions.amount) amount'), DB::raw('COUNT(*) count'))
            ->groupBy('provider_accounts.label')->get();

        $series = Transaction::where('direction', 'payin')->where('status', 'success')
            ->where('created_at', '>=', now()->subDays(6)->startOfDay())
            ->select(DB::raw('DATE(created_at) d'), DB::raw('SUM(amount) amount'), DB::raw('COUNT(*) count'))
            ->groupBy('d')->orderBy('d')->get();

        $wallets = LedgerAccount::whereIn('purpose', ['payin_wallet', 'main_wallet', 'commission_wallet'])
            ->select('purpose', DB::raw('SUM(balance) total'))->groupBy('purpose')->pluck('total', 'purpose');

        return $this->ok([
            'volume' => (int) ($success->a ?? 0),
            'charges' => (int) (clone $base)->where('status', 'success')->sum(DB::raw('charge + gst')),
            'platform_revenue' => (int) (clone $base)->where('status', 'success')->sum('platform_revenue'),
            'count' => $total,
            'success_count' => (int) ($success->c ?? 0),
            'failed_count' => (int) (($byStatus['failed']->c ?? 0) + ($byStatus['expired']->c ?? 0)),
            'pending_count' => (int) (($byStatus['pending']->c ?? 0) + ($byStatus['created']->c ?? 0) + ($byStatus['under_review']->c ?? 0)),
            'success_rate' => $total ? round(($success->c ?? 0) * 100 / $total, 1) : 0,
            'by_status' => $byStatus->map(fn ($r) => ['count' => (int) $r->c, 'amount' => (int) $r->a])->all(),
            'by_provider' => $byProvider,
            'series' => $series,
            'wallet_totals' => $wallets,
            'merchants' => [
                'total' => User::where('type', 'merchant')->count(),
                'active' => User::where('type', 'merchant')->where('status', 'active')->count(),
                'kyc_pending' => User::whereIn('type', ['merchant', 'partner'])->whereIn('kyc_status', ['pending', 'submitted'])->count(),
            ],
            'partners' => User::where('type', 'partner')->count(),
            'pending_approvals' => ApprovalRequest::where('status', 'pending')->count(),
            'open_disputes' => Dispute::whereNotIn('status', ['resolved_merchant', 'resolved_customer', 'closed'])->count(),
        ]);
    }
}
