<?php

namespace App\Http\Controllers\Partner;

use App\Http\Controllers\Controller;
use App\Models\KycDocument;
use App\Models\PlatformSetting;
use App\Models\SupportTicket;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ledger\LedgerService;
use App\Support\ApiError;
use App\Support\TransactionFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Partner (distributor / super distributor / white label) network management.
 * A partner only ever sees merchants whose parent_id is the partner.
 */
class PartnerController extends Controller
{
    public function dashboard(Request $request, LedgerService $ledger)
    {
        $p = $request->user();
        $network = $p->children()->pluck('id');
        $today = Transaction::whereIn('user_id', $network)->where('created_at', '>=', now()->startOfDay());
        $commission = $ledger->userAccount($p, 'commission_wallet');

        return $this->ok([
            'network' => [
                'merchants' => $network->count(),
                'active' => $p->children()->where('status', 'active')->count(),
                'kyc_pending' => $p->children()->whereIn('kyc_status', ['pending', 'submitted'])->count(),
            ],
            'today' => [
                'volume' => (int) (clone $today)->where('status', 'success')->sum('amount'),
                'count' => (clone $today)->count(),
                'commission' => (int) (clone $today)->where('status', 'success')->sum('partner_commission'),
            ],
            'commission_wallet' => ['balance' => (int) $commission->balance, 'available' => $commission->availableBalance()],
            'top_merchants' => Transaction::whereIn('user_id', $network)->where('status', 'success')->where('created_at', '>=', now()->subDays(30))
                ->join('users', 'users.id', '=', 'transactions.user_id')
                ->select('users.name', 'users.user_code', DB::raw('SUM(transactions.amount) volume'), DB::raw('SUM(transactions.partner_commission) commission'))
                ->groupBy('users.name', 'users.user_code')->orderByDesc('volume')->limit(5)->get(),
        ]);
    }

    public function merchants(Request $request)
    {
        $q = $request->user()->children()->with('pricingPlan:id,name')
            ->withCount(['services as active_services_count' => fn ($s) => $s->where('status', 'active')])->orderByDesc('id');
        if ($request->filled('q')) {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$request->q}%")->orWhere('mobile', 'like', "%{$request->q}%"));
        }
        return $this->paged($q, $request);
    }

    /** Onboarding request: creates an INACTIVE merchant pending MBNPAY KYC approval. */
    public function onboard(Request $request, LedgerService $ledger)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'business_name' => 'required|string|max:150',
            'email' => 'required|email|unique:users,email',
            'mobile' => 'required|digits:10|unique:users,mobile',
            'pan' => 'nullable|regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/',
            'gstin' => 'nullable|string|size:15',
            'address' => 'nullable|array',
        ]);
        $password = Str::password(14);
        $m = new User($data + ['type' => 'merchant', 'user_code' => User::nextUserCode(), 'parent_id' => $request->user()->id, 'status' => 'inactive', 'kyc_status' => 'pending']);
        $m->password = $password;
        $m->save();
        $ledger->userAccount($m, 'payin_wallet');
        $ledger->userAccount($m, 'main_wallet');
        return $this->ok(['merchant' => $m, 'temporary_password' => $password], 'Merchant submitted for MBNPAY approval', 201);
    }

    public function uploadMerchantKyc(Request $request, User $merchant)
    {
        $this->own($request, $merchant);
        $data = $request->validate(['doc_type' => 'required|in:pan,gst,aadhaar,cin,bank_proof,address_proof,other', 'doc_number' => 'nullable|string|max:40', 'file' => 'required|file|max:5120|mimes:pdf,jpg,jpeg,png']);
        $doc = KycDocument::create([
            'user_id' => $merchant->id, 'doc_type' => $data['doc_type'], 'doc_number' => $data['doc_number'] ?? null,
            'file_path' => $request->file('file')->store('kyc/'.$merchant->id, 'local'), 'submitted_by' => $request->user()->id,
        ]);
        if (in_array($merchant->kyc_status, ['pending', 'rejected'], true)) {
            $merchant->update(['kyc_status' => 'submitted']);
        }
        return $this->ok($doc, 'Uploaded', 201);
    }

    /** Service requests go to MBNPAY as a support ticket; partners cannot switch services on themselves. */
    public function requestService(Request $request, User $merchant)
    {
        $this->own($request, $merchant);
        $data = $request->validate(['services' => 'required|array|min:1', 'services.*' => 'string|exists:services,code', 'note' => 'nullable|string|max:1000']);
        $t = SupportTicket::create([
            'ticket_no' => 'TKT'.now()->format('ymd').Str::upper(Str::random(5)), 'user_id' => $request->user()->id, 'category' => 'service_request',
            'subject' => 'Service request for '.$merchant->user_code.' '.$merchant->name,
            'message' => 'Requested: '.implode(', ', $data['services'])."\n".($data['note'] ?? ''),
        ]);
        return $this->ok($t, 'Request sent to MBNPAY', 201);
    }

    /** Partners may move a merchant between the plans MBNPAY has approved for them. */
    public function setMerchantPlan(Request $request, User $merchant)
    {
        $this->own($request, $merchant);
        $planId = (int) $request->validate(['pricing_plan_id' => 'required|integer'])['pricing_plan_id'];
        $allowed = PlatformSetting::find('partner:'.$request->user()->id.':allowed_plans')?->value ?? [];
        if (! in_array($planId, array_map('intval', $allowed), true)) {
            throw ApiError::make('PLAN_NOT_ALLOWED', 'That pricing plan is not approved for your network.', 403);
        }
        $merchant->update(['pricing_plan_id' => $planId]);
        return $this->ok($merchant->load('pricingPlan:id,name'));
    }

    public function networkTransactions(Request $request)
    {
        $q = Transaction::whereIn('user_id', $request->user()->children()->pluck('id'))
            ->with('user:id,name,user_code', 'service:id,name')
            ->select(['id', 'txn_ref', 'user_id', 'service_id', 'merchant_order_id', 'amount', 'status', 'utr', 'partner_commission', 'created_at']);
        if ($request->filled('merchant_id')) {
            $this->own($request, User::findOrFail($request->merchant_id));
        }
        TransactionFilters::apply($q, $request->merge(['user_id' => $request->input('merchant_id')]));
        return $this->paged($q, $request);
    }

    public function commissionStatement(Request $request, LedgerService $ledger)
    {
        $acc = $ledger->userAccount($request->user(), 'commission_wallet');
        $q = $acc->entries()->with('journal:id,journal_ref,event,transaction_id')->orderByDesc('id');
        return response()->json($this->paged($q, $request)->toArray() + ['wallet' => ['balance' => (int) $acc->balance, 'available' => $acc->availableBalance()]]);
    }

    public function allowedPlans(Request $request)
    {
        $ids = PlatformSetting::find('partner:'.$request->user()->id.':allowed_plans')?->value ?? [];
        return $this->ok(\App\Models\PricingPlan::whereIn('id', $ids)->where('is_active', true)->get(['id', 'name', 'description']));
    }

    public function branding(Request $request)
    {
        $p = $request->user();
        if ($p->partner_tier !== 'white_label') {
            throw ApiError::make('NOT_WHITE_LABEL', 'Branding is available to white-label partners only.', 403);
        }
        if ($request->isMethod('put')) {
            $data = $request->validate(['brand_name' => 'nullable|string|max:60', 'primary_color' => 'nullable|regex:/^#[0-9a-fA-F]{6}$/', 'secondary_color' => 'nullable|regex:/^#[0-9a-fA-F]{6}$/', 'support_email' => 'nullable|email', 'support_phone' => 'nullable|string|max:15', 'logo' => 'nullable|image|max:1024']);
            $branding = $p->branding ?? [];
            if ($request->hasFile('logo')) {
                $branding['logo'] = $request->file('logo')->store('branding/'.$p->id, 'public');
            }
            // Custom domain is set by MBNPAY admins (needs DNS/SSL), not by the partner.
            $p->update(['branding' => array_merge($branding, collect($data)->except('logo')->filter()->all())]);
        }
        return $this->ok($p->branding);
    }

    private function own(Request $request, User $merchant): void
    {
        if ($merchant->parent_id !== $request->user()->id) {
            abort(404);
        }
    }
}
