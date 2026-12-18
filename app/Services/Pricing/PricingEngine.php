<?php

namespace App\Services\Pricing;

use App\Models\PricingRule;
use App\Models\ProviderAccount;
use App\Models\Service;
use App\Models\User;
use App\Support\ApiError;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolves which pricing rule applies to a transaction and freezes the result as a snapshot.
 * Precedence: user override (with provider) > user override > plan (with provider) > plan.
 * Inside each level the narrowest matching slab wins. Only rules effective at $at are considered,
 * so historical transactions keep the price that applied when they were processed.
 */
class PricingEngine
{
    public function resolveRule(User $user, Service $service, int $amount, ?ProviderAccount $account, ?CarbonInterface $at = null, ?string $method = null): PricingRule
    {
        $at ??= now();
        $providerId = $account?->provider_id;

        $levels = [
            fn (Builder $q) => $q->where('user_id', $user->id),
            fn (Builder $q) => $q->whereNull('user_id')->where('pricing_plan_id', $user->pricing_plan_id),
        ];

        foreach ($levels as $scope) {
            if ($scope === $levels[1] && ! $user->pricing_plan_id) {
                continue;
            }
            $rule = PricingRule::query()
                ->where('service_id', $service->id)
                ->where('is_active', true)
                ->where('effective_from', '<=', $at)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
                ->where('slab_min', '<=', $amount)
                ->where(fn ($q) => $q->whereNull('slab_max')->orWhere('slab_max', '>=', $amount))
                ->where(fn ($q) => $q->whereNull('provider_id')->orWhere('provider_id', $providerId))
                ->where(fn ($q) => $q->whereNull('payment_method')->orWhere('payment_method', $method))
                ->where($scope)
                ->orderByRaw('CASE WHEN provider_id IS NULL THEN 1 ELSE 0 END')
                ->orderByRaw('CASE WHEN payment_method IS NULL THEN 1 ELSE 0 END')
                ->orderByDesc('slab_min')
                ->orderByDesc('effective_from')
                ->first();

            if ($rule) {
                return $rule;
            }
        }

        throw ApiError::make('PRICING_NOT_CONFIGURED', "No pricing configured for {$service->name}. Contact support.", 422);
    }

    /** Returns [breakdown, snapshot, rule]. */
    public function quote(User $user, Service $service, int $amount, ?ProviderAccount $account, string $direction = 'payin', ?CarbonInterface $at = null): array
    {
        $rule = $this->resolveRule($user, $service, $amount, $account, $at);
        $breakdown = PricingCalculator::calculate($amount, $rule->toArray(), $direction);

        $snapshot = [
            'rule_id' => $rule->id,
            'source' => $rule->user_id ? 'user_override' : 'plan:'.$rule->pricing_plan_id,
            'charge_type' => $rule->charge_type,
            'charge_value' => $rule->charge_value,
            'min_charge' => $rule->min_charge,
            'max_charge' => $rule->max_charge,
            'gst_percent' => $rule->gst_percent,
            'commission_type' => $rule->commission_type,
            'commission_value' => $rule->commission_value,
            'provider_cost_type' => $rule->provider_cost_type,
            'provider_cost_value' => $rule->provider_cost_value,
            'priced_at' => ($at ?? now())->toIso8601String(),
        ];

        return [$breakdown, $snapshot, $rule];
    }
}
