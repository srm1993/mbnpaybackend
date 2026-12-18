<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Settlement;
use App\Models\User;
use App\Services\Payments\SettlementService;
use App\Services\Security\AuditLogger;
use App\Support\Money;
use Illuminate\Http\Request;

class SettlementController extends Controller
{
    public function index(Request $request)
    {
        $q = Settlement::with('user:id,name,user_code', 'bankAccount', 'approver:id,name')->orderByDesc('id');
        foreach (['status', 'user_id', 'wallet'] as $f) {
            if ($request->filled($f)) {
                $q->where($f, $request->input($f));
            }
        }
        return $this->paged($q, $request);
    }

    /** Finance initiates a settlement on behalf of a merchant/partner. */
    public function store(Request $request, SettlementService $service)
    {
        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'amount' => 'required|numeric|min:1',
            'bank_account_id' => 'required|exists:bank_accounts,id',
            'wallet' => 'nullable|in:payin_wallet,commission_wallet',
        ]);
        $s = $service->request(User::findOrFail($data['user_id']), Money::toPaise((string) $data['amount']), $data['bank_account_id'], $request->user(), $data['wallet'] ?? 'payin_wallet');
        return $this->ok($s, 'Settlement submitted for approval', 201);
    }

    public function eligible(User $user, SettlementService $service)
    {
        return $this->ok(['payin_wallet' => $service->eligibleAmount($user), 'commission_wallet' => $service->eligibleAmount($user, 'commission_wallet')]);
    }

    public function complete(Request $request, Settlement $settlement, SettlementService $service, AuditLogger $audit)
    {
        $data = $request->validate(['utr' => 'required|string|max:40']);
        $s = $service->complete($settlement, $data['utr'], $request->user());
        $audit->log('settlement.completed', $s, null, $data);
        return $this->ok($s);
    }

    public function fail(Request $request, Settlement $settlement, SettlementService $service, AuditLogger $audit)
    {
        $data = $request->validate(['reason' => 'required|string|min:5']);
        $s = $service->fail($settlement, $data['reason'], $request->user());
        $audit->log('settlement.failed', $s, null, $data, $data['reason']);
        return $this->ok($s);
    }
}
