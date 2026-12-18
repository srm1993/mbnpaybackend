<?php

namespace App\Services\Routing;

use App\Models\MerchantService;
use App\Models\ProviderAccount;
use App\Models\ProviderService;
use App\Models\RoutingRule;
use App\Models\Service;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Collection;

/**
 * Chooses the provider account that processes a NEW transaction.
 * Existing transactions never re-route: refunds/status checks always use $txn->provider_account_id.
 *
 * Order of decision:
 *  1. Provider pinned on the merchant's service assignment (merchant-based routing).
 *  2. Active routing rules for the service, by rule priority (manual, merchant, partner, amount,
 *     state, percentage, cost, success_rate, availability, payout_balance, priority).
 *  3. Default provider service, then lowest provider_service.priority.
 * Only candidates whose provider, account and provider-service are all active are eligible.
 */
class RoutingEngine
{
    /** @return Collection<int, ProviderService> eligible candidates, best first */
    public function candidates(Service $service, int $amount): Collection
    {
        return ProviderService::query()
            ->with('providerAccount.provider')
            ->where('service_id', $service->id)
            ->where('is_active', true)
            ->where('min_amount', '<=', $amount)
            ->where('max_amount', '>=', $amount)
            ->get()
            ->filter(fn (ProviderService $ps) => $ps->providerAccount?->isUsable())
            ->sortBy([['is_default', 'desc'], ['priority', 'asc']])
            ->values();
    }

    /**
     * @return array{0: ProviderAccount, 1: string} chosen account and the reason (for audit/debug)
     */
    public function choose(User $user, Service $service, MerchantService $assignment, int $amount, array $context = [], array $exclude = []): array
    {
        $candidates = $this->candidates($service, $amount)->reject(fn ($ps) => in_array($ps->provider_account_id, $exclude, true));
        if ($candidates->isEmpty()) {
            throw ApiError::make('NO_PROVIDER_AVAILABLE', 'No active provider is available for this service right now.', 503);
        }
        $byAccount = $candidates->keyBy('provider_account_id');

        // 1. Merchant-pinned provider
        if ($assignment->provider_account_id) {
            if ($byAccount->has($assignment->provider_account_id)) {
                return [$byAccount[$assignment->provider_account_id]->providerAccount, 'merchant_pinned'];
            }
            if (empty($exclude)) {
                throw ApiError::make('ASSIGNED_PROVIDER_INACTIVE', 'The provider assigned to your account for this service is currently inactive.', 503);
            }
        }

        // 2. Rules
        $rules = RoutingRule::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('service_id')->orWhere('service_id', $service->id))
            ->orderBy('priority')
            ->get();

        foreach ($rules as $rule) {
            $picked = $this->applyRule($rule, $user, $amount, $candidates, $context);
            if ($picked) {
                return [$picked->providerAccount, 'rule:'.$rule->id.':'.$rule->strategy];
            }
        }

        // 3. Default / priority
        return [$candidates->first()->providerAccount, 'default'];
    }

    private function applyRule(RoutingRule $rule, User $user, int $amount, Collection $candidates, array $ctx): ?ProviderService
    {
        $c = $rule->conditions ?? [];
        $target = fn () => $rule->provider_account_id ? $candidates->firstWhere('provider_account_id', $rule->provider_account_id) : null;

        // Optional amount window on any rule
        if (isset($c['min_amount']) && $amount < (int) $c['min_amount']) return null;
        if (isset($c['max_amount']) && $amount > (int) $c['max_amount']) return null;

        return match ($rule->strategy) {
            'manual', 'amount' => $target(),
            'merchant' => in_array($user->id, $c['user_ids'] ?? [], false) ? $target() : null,
            'partner' => $user->parent_id && in_array($user->parent_id, $c['partner_ids'] ?? [], false) ? $target() : null,
            'state' => isset($ctx['state']) && in_array($ctx['state'], $c['states'] ?? [], true) ? $target() : null,
            'percentage' => $this->weighted($candidates, $rule->weights ?? []),
            'priority' => $candidates->sortBy('priority')->first(),
            'cost' => $this->cheapest($candidates, $amount),
            'success_rate' => $this->bestSuccessRate($candidates),
            'availability' => $candidates->first(fn ($ps) => $ps->providerAccount->provider->health === 'up'),
            'payout_balance' => $candidates->filter(fn ($ps) => $ps->providerAccount->payout_balance >= $amount)->sortByDesc(fn ($ps) => $ps->providerAccount->payout_balance)->first(),
            default => null,
        };
    }

    private function weighted(Collection $candidates, array $weights): ?ProviderService
    {
        $pool = $candidates->map(fn ($ps) => [$ps, (int) ($weights[$ps->provider_account_id] ?? $ps->weight)])->filter(fn ($x) => $x[1] > 0)->values();
        $total = $pool->sum(fn ($x) => $x[1]);
        if ($total <= 0) {
            return null;
        }
        $roll = random_int(1, $total);
        foreach ($pool as [$ps, $w]) {
            $roll -= $w;
            if ($roll <= 0) {
                return $ps;
            }
        }
        return $pool->last()[0];
    }

    /** Uses provider_cost configured on the account's settings: {"cost_percent": 0.35, "cost_fixed": 0} */
    private function cheapest(Collection $candidates, int $amount): ?ProviderService
    {
        return $candidates->sortBy(function ($ps) use ($amount) {
            $s = $ps->providerAccount->settings ?? [];
            return ($amount * (float) ($s['cost_percent'] ?? 0) / 100) + (float) ($s['cost_fixed'] ?? 0);
        })->first();
    }

    /** Success rate over the last 2 hours of finalized pay-ins; needs at least 20 samples to count. */
    private function bestSuccessRate(Collection $candidates): ?ProviderService
    {
        $ids = $candidates->pluck('provider_account_id');
        $stats = Transaction::query()
            ->selectRaw("provider_account_id, SUM(CASE WHEN status='success' THEN 1 ELSE 0 END) ok, COUNT(*) total")
            ->whereIn('provider_account_id', $ids)
            ->whereIn('status', ['success', 'failed', 'expired'])
            ->where('created_at', '>=', now()->subHours(2))
            ->groupBy('provider_account_id')
            ->get()->keyBy('provider_account_id');

        return $candidates->sortByDesc(function ($ps) use ($stats) {
            $s = $stats[$ps->provider_account_id] ?? null;
            return ($s && $s->total >= 20) ? $s->ok / $s->total : 0.5;
        })->first();
    }
}
