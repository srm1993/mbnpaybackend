<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RoutingRule;
use App\Models\Service;
use App\Models\User;
use App\Services\Routing\RoutingEngine;
use App\Services\Security\AuditLogger;
use App\Support\Money;
use Illuminate\Http\Request;

class RoutingRuleController extends Controller
{
    public const STRATEGIES = ['manual', 'merchant', 'partner', 'amount', 'state', 'percentage', 'priority', 'cost', 'success_rate', 'availability', 'payout_balance'];

    public function index()
    {
        return $this->ok(RoutingRule::with('service:id,name', 'providerAccount:id,label')->orderBy('priority')->get());
    }

    public function save(Request $request, AuditLogger $audit, ?RoutingRule $rule = null)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'service_id' => 'nullable|exists:services,id',
            'strategy' => 'required|in:'.implode(',', self::STRATEGIES),
            'conditions' => 'nullable|array',
            'provider_account_id' => 'nullable|required_if:strategy,manual,merchant,partner,amount,state|exists:provider_accounts,id',
            'weights' => 'nullable|array',
            'priority' => 'integer|min:1|max:10000',
            'is_active' => 'boolean',
        ]);
        $before = $rule?->toArray();
        $rule ??= new RoutingRule();
        $rule->fill($data)->save();
        $audit->log('routing_rule.saved', $rule, $before, $data);
        return $this->ok($rule);
    }

    public function destroy(RoutingRule $rule, AuditLogger $audit)
    {
        $rule->delete();
        $audit->log('routing_rule.deleted', $rule, $rule->toArray());
        return $this->ok(null, 'Deleted');
    }

    /** Dry-run: which provider would a new transaction use right now? */
    public function simulate(Request $request, RoutingEngine $engine)
    {
        $data = $request->validate(['user_id' => 'required|exists:users,id', 'service_id' => 'required|exists:services,id', 'amount' => 'required|numeric|min:1', 'state' => 'nullable|string']);
        $user = User::findOrFail($data['user_id']);
        $service = Service::findOrFail($data['service_id']);
        $assignment = $user->services()->where('service_id', $service->id)->first() ?? new \App\Models\MerchantService();
        [$account, $reason] = $engine->choose($user, $service, $assignment, Money::toPaise((string) $data['amount']), ['state' => $data['state'] ?? null]);
        return $this->ok(['provider_account' => $account->only(['id', 'label']), 'provider' => $account->provider->name, 'reason' => $reason]);
    }
}
