<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PricingPlan;
use App\Models\PricingRule;
use App\Models\Service;
use App\Models\User;
use App\Services\Pricing\PricingCalculator;
use App\Services\Pricing\PricingEngine;
use App\Services\Security\AuditLogger;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Packages (plans) and pricing rules. Rules are versioned: editing a rule closes the old version
 * (effective_to = now) and creates a new one, so historical transactions keep their original price.
 */
class PricingController extends Controller
{
    public function plans()
    {
        return $this->ok(PricingPlan::withCount('users')->with('rules.service:id,name,code')->orderBy('name')->get());
    }

    public function savePlan(Request $request, AuditLogger $audit, ?PricingPlan $plan = null)
    {
        $data = $request->validate(['name' => 'required|string|max:80', 'description' => 'nullable|string|max:255', 'is_active' => 'boolean']);
        $plan ??= new PricingPlan(['created_by' => $request->user()->id]);
        $plan->fill($data)->save();
        $audit->log('pricing_plan.saved', $plan, null, $data);
        return $this->ok($plan);
    }

    /** Duplicate a package with all its current rules ("Copy Package"). */
    public function copyPlan(PricingPlan $plan, Request $request, AuditLogger $audit)
    {
        $copy = DB::transaction(function () use ($plan, $request) {
            $copy = $plan->replicate(['users_count']);
            $copy->name = $plan->name.' (copy)';
            $copy->created_by = $request->user()->id;
            $copy->save();
            $plan->rules()->where('is_active', true)->whereNull('effective_to')->get()->each(function (PricingRule $r) use ($copy) {
                $n = $r->replicate();
                $n->pricing_plan_id = $copy->id;
                $n->effective_from = now();
                $n->save();
            });
            return $copy;
        });
        $audit->log('pricing_plan.copied', $copy, ['from' => $plan->id]);
        return $this->ok($copy->load('rules'));
    }

    public function rules(Request $request)
    {
        $q = PricingRule::with('service:id,name,code', 'provider:id,name', 'plan:id,name', 'user:id,name,user_code')->orderByDesc('id');
        foreach (['pricing_plan_id', 'user_id', 'service_id'] as $f) {
            if ($request->filled($f)) {
                $q->where($f, $request->input($f));
            }
        }
        if (! $request->boolean('history')) {
            $q->whereNull('effective_to')->where('is_active', true);
        }
        return $this->paged($q, $request);
    }

    public function storeRule(Request $request, AuditLogger $audit)
    {
        $data = $this->validateRule($request);
        $rule = PricingRule::create($data + ['created_by' => $request->user()->id, 'effective_from' => $data['effective_from'] ?? now()]);
        $audit->log('pricing_rule.created', $rule, null, $data);
        return $this->ok($rule, 'Pricing rule created', 201);
    }

    /** Versioned update. */
    public function updateRule(Request $request, PricingRule $rule, AuditLogger $audit)
    {
        $data = $this->validateRule($request);
        $new = DB::transaction(function () use ($rule, $data, $request) {
            $from = isset($data['effective_from']) ? \Carbon\Carbon::parse($data['effective_from']) : now();
            $rule->update(['effective_to' => $from]);
            $n = $rule->replicate();
            $n->fill($data + ['effective_from' => $from, 'effective_to' => null, 'created_by' => $request->user()->id]);
            $n->save();
            return $n;
        });
        $audit->log('pricing_rule.versioned', $new, $rule->toArray(), $new->toArray());
        return $this->ok($new);
    }

    public function deactivateRule(PricingRule $rule, AuditLogger $audit)
    {
        $rule->update(['effective_to' => now()]);
        $audit->log('pricing_rule.ended', $rule);
        return $this->ok($rule);
    }

    /** Preview the exact breakdown for a user/service/amount (amount in rupees). */
    public function preview(Request $request, PricingEngine $engine)
    {
        $data = $request->validate(['user_id' => 'required|exists:users,id', 'service_id' => 'required|exists:services,id', 'amount' => 'required|numeric|min:1']);
        $user = User::findOrFail($data['user_id']);
        $service = Service::findOrFail($data['service_id']);
        [$b, $snap] = $engine->quote($user, $service, Money::toPaise((string) $data['amount']), null, $service->direction);
        return $this->ok(['breakdown' => $b, 'rule' => $snap]);
    }

    /** Stateless calculator used by the rule editor. */
    public function calculate(Request $request)
    {
        $rule = $request->input('rule', []);
        return $this->ok(PricingCalculator::calculate(Money::toPaise((string) $request->input('amount', '1000')), $rule, $request->input('direction', 'payin')));
    }

    private function validateRule(Request $request): array
    {
        return $request->validate([
            'pricing_plan_id' => 'nullable|required_without:user_id|exists:pricing_plans,id',
            'user_id' => 'nullable|required_without:pricing_plan_id|exists:users,id',
            'service_id' => 'required|exists:services,id',
            'provider_id' => 'nullable|exists:providers,id',
            'payment_method' => 'nullable|string|max:30',
            'slab_min' => 'required|integer|min:0',
            'slab_max' => 'nullable|integer|gte:slab_min',
            'charge_type' => 'required|in:fixed,percent',
            'charge_value' => 'required|numeric|min:0',
            'min_charge' => 'nullable|integer|min:0',
            'max_charge' => 'nullable|integer|min:0',
            'gst_percent' => 'required|numeric|min:0|max:28',
            'commission_type' => 'required|in:fixed,percent,share_of_charge',
            'commission_value' => 'required|numeric|min:0',
            'provider_cost_type' => 'required|in:fixed,percent',
            'provider_cost_value' => 'required|numeric|min:0',
            'effective_from' => 'nullable|date',
        ]);
    }
}
