<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Ledger\LedgerService;
use App\Services\Security\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Merchants and partners (type=merchant|partner). */
class UserController extends Controller
{
    public function index(Request $request)
    {
        $type = $request->input('type', 'merchant');
        $q = User::query()->whereIn('type', [$type])
            ->with(['parent:id,name,user_code', 'pricingPlan:id,name'])
            ->withCount(['services as active_services_count' => fn ($s) => $s->where('status', 'active')]);

        foreach (['status', 'kyc_status', 'partner_tier', 'parent_id', 'risk_level'] as $f) {
            if ($request->filled($f)) {
                $q->where($f, $request->input($f));
            }
        }
        if ($request->filled('q')) {
            $t = '%'.$request->q.'%';
            $q->where(fn ($w) => $w->where('name', 'like', $t)->orWhere('business_name', 'like', $t)
                ->orWhere('email', 'like', $t)->orWhere('mobile', 'like', $t)->orWhere('user_code', $request->q));
        }
        if ($request->boolean('not_working')) {
            $q->whereDoesntHave('transactions', fn ($t) => $t->where('created_at', '>=', now()->subDays(30)));
        }

        $page = $this->paged($q->orderByDesc('id'), $request);
        $ids = collect($page->items())->pluck('id');
        $balances = DB::table('ledger_accounts')->whereIn('user_id', $ids)->select('user_id', 'purpose', 'balance')->get()->groupBy('user_id');
        $page->getCollection()->transform(function (User $u) use ($balances) {
            $b = collect($balances[$u->id] ?? [])->pluck('balance', 'purpose');
            $u->setAttribute('wallets', ['payin_wallet' => (int) ($b['payin_wallet'] ?? 0), 'main_wallet' => (int) ($b['main_wallet'] ?? 0), 'commission_wallet' => (int) ($b['commission_wallet'] ?? 0)]);
            return $u;
        });

        $summary = User::where('type', $type)->selectRaw("COUNT(*) total, SUM(status='active') active, SUM(status<>'active') disabled")->first();
        return response()->json($page->toArray() + ['summary' => $summary]);
    }

    public function store(Request $request, AuditLogger $audit, LedgerService $ledger)
    {
        $data = $request->validate([
            'type' => 'required|in:merchant,partner',
            'partner_tier' => 'nullable|required_if:type,partner|in:distributor,super_distributor,white_label',
            'parent_id' => ['nullable', Rule::exists('users', 'id')->where('type', 'partner')],
            'name' => 'required|string|max:120',
            'business_name' => 'nullable|string|max:150',
            'email' => 'required|email|unique:users,email',
            'mobile' => 'required|digits:10|unique:users,mobile',
            'pan' => 'nullable|regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/',
            'gstin' => 'nullable|string|size:15',
            'pricing_plan_id' => 'nullable|exists:pricing_plans,id',
            'address' => 'nullable|array',
            'password' => 'nullable|string|min:10',
        ]);
        $password = $data['password'] ?? Str::password(14);
        unset($data['password']);

        $user = new User($data + ['user_code' => User::nextUserCode(), 'status' => 'inactive', 'kyc_status' => 'pending']);
        $user->password = $password;
        $user->save();

        // Create wallets up-front so they appear (at zero) in reports.
        foreach (['payin_wallet', 'main_wallet'] as $w) {
            $ledger->userAccount($user, $w);
        }
        if ($user->isPartner()) {
            $ledger->userAccount($user, 'commission_wallet');
        }

        $audit->log('user.created', $user, null, $user->only(['type', 'name', 'email', 'mobile', 'parent_id']));
        return $this->ok(['user' => $user, 'temporary_password' => $request->filled('password') ? null : $password], 'Account created (inactive until KYC and activation).', 201);
    }

    public function show(User $user)
    {
        abort_if($user->isAdmin(), 404);
        $user->load(['parent:id,name,user_code', 'pricingPlan', 'services.service', 'services.providerAccount:id,label', 'kycDocuments', 'bankAccounts', 'statusLogs.actor:id,name', 'ledgerAccounts']);
        $user->setAttribute('api_credentials', $user->apiCredentials()->get());
        $user->setAttribute('network_count', $user->isPartner() ? $user->children()->count() : null);
        return $this->ok($user);
    }

    public function update(Request $request, User $user, AuditLogger $audit)
    {
        abort_if($user->isAdmin(), 404);
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'business_name' => 'nullable|string|max:150',
            'email' => ['sometimes', 'email', Rule::unique('users')->ignore($user->id)],
            'mobile' => ['sometimes', 'digits:10', Rule::unique('users')->ignore($user->id)],
            'pan' => 'nullable|regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/',
            'gstin' => 'nullable|string|size:15',
            'address' => 'nullable|array',
            'pricing_plan_id' => 'nullable|exists:pricing_plans,id',
            'parent_id' => ['nullable', Rule::exists('users', 'id')->where('type', 'partner')],
            'branding' => 'nullable|array',
        ]);
        $before = $user->only(array_keys($data));
        $user->fill($data)->save();
        $audit->log('user.updated', $user, $before, $data);
        return $this->ok($user);
    }

    /** status: active | inactive | suspended | blocked  (reason mandatory) */
    public function changeStatus(Request $request, User $user, AuditLogger $audit)
    {
        abort_if($user->isAdmin(), 404);
        $data = $request->validate(['status' => 'required|in:active,inactive,suspended,blocked', 'reason' => 'required|string|min:5|max:500']);
        if ($data['status'] === 'active' && ! $user->isKycApproved()) {
            return response()->json(['status' => 'failed', 'error_code' => 'KYC_NOT_APPROVED', 'message' => 'Approve KYC before activating the account.'], 422);
        }
        $audit->changeUserField($user, 'status', $data['status'], $data['reason']);
        return $this->ok($user->fresh(), 'Status updated');
    }

    public function changeRisk(Request $request, User $user, AuditLogger $audit)
    {
        $data = $request->validate(['risk_level' => 'required|in:low,medium,high', 'reason' => 'required|string|min:5']);
        $audit->changeUserField($user, 'risk_level', $data['risk_level'], $data['reason']);
        return $this->ok($user->fresh());
    }

    public function resetPassword(User $user, AuditLogger $audit)
    {
        abort_if($user->isAdmin(), 404);
        $password = Str::password(14);
        $user->password = $password;
        $user->save();
        $user->tokens()->delete();
        $audit->log('user.password_reset', $user);
        return $this->ok(['temporary_password' => $password]);
    }

    public function logoutAll(User $user, AuditLogger $audit)
    {
        $user->tokens()->delete();
        $audit->log('user.sessions_revoked', $user);
        return $this->ok(null, 'All sessions signed out');
    }
}
