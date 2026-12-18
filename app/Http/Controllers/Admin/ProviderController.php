<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Provider;
use App\Models\ProviderAccount;
use App\Models\ProviderService;
use App\Models\Service;
use App\Services\Providers\ProviderRegistry;
use App\Services\Security\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Providers -> provider accounts -> provider services. Each level has its own active switch.
 * Switching providers only affects NEW transactions; existing ones keep their provider for status,
 * reconciliation and refunds.
 */
class ProviderController extends Controller
{
    public function index()
    {
        $providers = Provider::with(['accounts.services.service'])->orderBy('name')->get();
        $providers->each(fn ($p) => $p->accounts->each(fn ($a) => $a->setAttribute('credentials_masked', $a->maskedCredentials())));
        return $this->ok(['providers' => $providers, 'adapters' => app(ProviderRegistry::class)->available()]);
    }

    public function store(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'code' => 'required|alpha_dash|max:40|unique:providers,code',
            'name' => 'required|string|max:80',
            'adapter' => ['required', Rule::in(app(ProviderRegistry::class)->available())],
        ]);
        $p = Provider::create($data + ['is_active' => false]);
        $audit->log('provider.created', $p, null, $data);
        return $this->ok($p, 'Provider created (inactive)', 201);
    }

    public function update(Request $request, Provider $provider, AuditLogger $audit)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:80',
            'is_active' => 'sometimes|boolean',
            'health' => 'sometimes|in:up,degraded,down',
            'reason' => 'required_with:is_active|string|min:3',
        ]);
        $before = $provider->only(['name', 'is_active', 'health']);
        $provider->fill(collect($data)->except('reason')->all())->save();
        $audit->log('provider.updated', $provider, $before, $data, $data['reason'] ?? null);
        return $this->ok($provider);
    }

    public function storeAccount(Request $request, Provider $provider, AuditLogger $audit)
    {
        $data = $this->validateAccount($request, true);
        $acc = $provider->accounts()->create($data + ['is_active' => false]);
        $audit->log('provider_account.created', $acc, null, collect($data)->except('credentials')->all());
        return $this->ok($acc, 'Provider account created (inactive)', 201);
    }

    public function updateAccount(Request $request, ProviderAccount $account, AuditLogger $audit)
    {
        $data = $this->validateAccount($request, false);
        $before = $account->only(['label', 'environment', 'is_active', 'base_url', 'daily_limit']);
        if (isset($data['credentials'])) {
            // Merge so admins can rotate one key without re-typing the others; blank values are ignored.
            $data['credentials'] = array_merge($account->credentials ?? [], array_filter($data['credentials'], fn ($v) => $v !== null && $v !== ''));
        }
        $account->fill($data)->save();
        $audit->log('provider_account.updated', $account, $before, collect($data)->except('credentials')->all() + (isset($data['credentials']) ? ['credentials' => 'rotated'] : []), $request->input('reason'));
        return $this->ok($account);
    }

    public function testAccount(ProviderAccount $account)
    {
        return $this->ok($account->adapter()->healthCheck());
    }

    /** Enable a service on a provider account, or change its toggle/priority/limits. */
    public function upsertService(Request $request, ProviderAccount $account, AuditLogger $audit)
    {
        $data = $request->validate([
            'service_id' => 'required|exists:services,id',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'priority' => 'integer|min:1|max:1000',
            'weight' => 'integer|min:0|max:1000',
            'min_amount' => 'integer|min:100',
            'max_amount' => 'integer|gt:min_amount',
        ]);
        $service = Service::findOrFail($data['service_id']);
        $supported = $account->adapter()->supportedServices();
        if (! in_array($service->code, $supported, true)) {
            return response()->json(['status' => 'failed', 'error_code' => 'UNSUPPORTED_SERVICE', 'message' => "{$account->provider->name} does not support {$service->name}."], 422);
        }
        if (! empty($data['is_default'])) {
            // Only one default provider per service.
            ProviderService::where('service_id', $service->id)->update(['is_default' => false]);
        }
        $ps = ProviderService::updateOrCreate(['provider_account_id' => $account->id, 'service_id' => $service->id], $data);
        $audit->log('provider_service.saved', $ps, null, $data);
        return $this->ok($ps->load('service'));
    }

    /** "API switching": make one provider account the default for new transactions of a service. */
    public function switchDefault(Request $request, AuditLogger $audit)
    {
        $data = $request->validate(['service_id' => 'required|exists:services,id', 'provider_account_id' => 'required|exists:provider_accounts,id', 'reason' => 'required|string|min:3']);
        $ps = ProviderService::where('provider_account_id', $data['provider_account_id'])->where('service_id', $data['service_id'])->firstOrFail();
        ProviderService::where('service_id', $data['service_id'])->update(['is_default' => false]);
        $ps->update(['is_default' => true, 'is_active' => true]);
        $audit->log('provider_service.default_switched', $ps, null, $data, $data['reason']);
        return $this->ok($ps, 'Default provider switched. Existing transactions are unaffected.');
    }

    public function services()
    {
        return $this->ok(Service::with('providerServices.providerAccount:id,label,is_active,provider_id')->orderBy('direction')->orderBy('name')->get());
    }

    public function updateService(Request $request, Service $service, AuditLogger $audit)
    {
        $data = $request->validate(['is_active' => 'sometimes|boolean', 'is_live_ready' => 'sometimes|boolean', 'name' => 'sometimes|string']);
        $before = $service->only(array_keys($data));
        $service->fill($data)->save();
        $audit->log('service.updated', $service, $before, $data);
        return $this->ok($service);
    }

    private function validateAccount(Request $request, bool $creating): array
    {
        return $request->validate([
            'label' => ($creating ? 'required' : 'sometimes').'|string|max:80',
            'environment' => ($creating ? 'required' : 'sometimes').'|in:sandbox,production',
            'credentials' => ($creating ? 'required' : 'sometimes').'|array',
            'credentials.*' => 'nullable|string|max:500',
            'base_url' => 'nullable|url',
            'settings' => 'nullable|array',
            'is_active' => 'sometimes|boolean',
            'daily_limit' => 'nullable|integer|min:0',
        ]);
    }
}
