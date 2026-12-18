<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MerchantService;
use App\Models\ProviderService;
use App\Models\Service;
use App\Models\User;
use App\Services\Security\AuditLogger;
use Illuminate\Http\Request;

/** Assign services to a merchant/partner, each with its own status, limits and optional pinned provider. */
class MerchantServiceController extends Controller
{
    public function index(User $user)
    {
        $assigned = $user->services()->with('service', 'providerAccount.provider')->get()->keyBy('service_id');
        $catalogue = Service::orderBy('direction')->orderBy('name')->get()->map(function (Service $s) use ($assigned) {
            $s->setAttribute('assignment', $assigned[$s->id] ?? null);
            return $s;
        });
        return $this->ok($catalogue);
    }

    public function upsert(Request $request, User $user, AuditLogger $audit)
    {
        abort_if($user->isAdmin(), 404);
        $data = $request->validate([
            'service_id' => 'required|exists:services,id',
            'status' => 'required|in:active,inactive,suspended',
            'provider_account_id' => 'nullable|exists:provider_accounts,id',
            'min_amount' => 'nullable|integer|min:100',
            'max_amount' => 'nullable|integer|min:100',
            'daily_amount_limit' => 'nullable|integer|min:0',
            'monthly_amount_limit' => 'nullable|integer|min:0',
            'daily_count_limit' => 'nullable|integer|min:0',
            'settlement_cycle' => 'nullable|in:T+0,T+1,T+2,manual',
            'reason' => 'nullable|string|max:300',
        ]);
        if (! empty($data['provider_account_id']) && ! ProviderService::where('provider_account_id', $data['provider_account_id'])->where('service_id', $data['service_id'])->exists()) {
            return response()->json(['status' => 'failed', 'error_code' => 'PROVIDER_SERVICE_MISSING', 'message' => 'That provider account is not configured for this service.'], 422);
        }
        $existing = MerchantService::where('user_id', $user->id)->where('service_id', $data['service_id'])->first();
        $ms = MerchantService::updateOrCreate(
            ['user_id' => $user->id, 'service_id' => $data['service_id']],
            collect($data)->except(['reason', 'service_id'])->all() + ['assigned_by' => $request->user()->id]
        );
        $audit->log($existing ? 'merchant_service.updated' : 'merchant_service.assigned', $ms, $existing?->toArray(), $data, $data['reason'] ?? null);
        return $this->ok($ms->load('service', 'providerAccount'));
    }

    public function destroy(User $user, MerchantService $assignment, AuditLogger $audit)
    {
        abort_unless($assignment->user_id === $user->id, 404);
        $assignment->delete();
        $audit->log('merchant_service.removed', $assignment, $assignment->toArray());
        return $this->ok(null, 'Service removed');
    }
}
