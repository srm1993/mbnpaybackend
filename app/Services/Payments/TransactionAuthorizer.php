<?php

namespace App\Services\Payments;

use App\Models\ApiCredential;
use App\Models\MerchantService;
use App\Models\Service;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ApiError;

/**
 * Enforces the MBNPAY business control hierarchy. EVERY applicable level must pass before a
 * financial transaction is created - activating one switch never bypasses another.
 *
 *  user account active -> KYC approved -> (API) credential active + direction enabled
 *  -> service exists & live -> service assigned to user & active -> amount within service/assignment limits
 *  -> daily / monthly amount and count limits -> (provider checks happen in RoutingEngine)
 */
class TransactionAuthorizer
{
    public function authorize(User $user, string $serviceCode, int $amount, string $direction, ?ApiCredential $credential = null): array
    {
        if (! $user->isActive()) {
            throw ApiError::make('ACCOUNT_'.strtoupper($user->status), "Your account is {$user->status}. New transactions are not allowed.", 403);
        }
        if (! $user->isKycApproved()) {
            throw ApiError::make('KYC_NOT_APPROVED', 'KYC approval is required before transacting.', 403);
        }
        if ($user->parent_id && $user->parent && in_array($user->parent->status, ['blocked', 'suspended'], true)) {
            throw ApiError::make('PARTNER_RESTRICTED', 'Your onboarding partner account is restricted. Contact support.', 403);
        }

        if ($credential) {
            if ($credential->status !== 'active') {
                throw ApiError::make('API_KEY_'.strtoupper($credential->status), 'API credentials are not active.', 401);
            }
            $enabled = $direction === 'payin' ? $credential->payin_enabled : $credential->payout_enabled;
            if (! $enabled) {
                throw ApiError::make(strtoupper($direction).'_API_DISABLED', ucfirst($direction).' API access is not activated for your account.', 403);
            }
        }

        if ($direction === 'payout' && ! config('mbnpay.payouts_enabled')) {
            throw ApiError::make('PAYOUTS_NOT_LIVE', 'Payout services are not live yet.', 403);
        }

        $service = Service::where('code', $serviceCode)->first();
        if (! $service || $service->direction !== $direction) {
            throw ApiError::make('SERVICE_NOT_FOUND', "Unknown {$direction} service '{$serviceCode}'.", 422);
        }
        if (! $service->is_active || ! $service->is_live_ready) {
            throw ApiError::make('SERVICE_UNAVAILABLE', "{$service->name} is not available at the moment.", 403);
        }

        $assignment = MerchantService::where('user_id', $user->id)->where('service_id', $service->id)->first();
        if (! $assignment) {
            throw ApiError::make('SERVICE_NOT_ASSIGNED', "{$service->name} is not enabled for your account.", 403);
        }
        if ($assignment->status !== 'active') {
            throw ApiError::make('SERVICE_'.strtoupper($assignment->status), "{$service->name} is {$assignment->status} for your account.", 403);
        }

        if ($amount < 100) {
            throw ApiError::make('AMOUNT_TOO_LOW', 'Minimum amount is ₹1.00.', 422);
        }
        if ($assignment->min_amount && $amount < $assignment->min_amount) {
            throw ApiError::make('AMOUNT_BELOW_LIMIT', 'Amount is below your minimum per-transaction limit.', 422);
        }
        if ($assignment->max_amount && $amount > $assignment->max_amount) {
            throw ApiError::make('AMOUNT_ABOVE_LIMIT', 'Amount exceeds your maximum per-transaction limit.', 422);
        }

        $this->checkVelocity($user, $service, $assignment, $amount);

        return [$service, $assignment];
    }

    private function checkVelocity(User $user, Service $service, MerchantService $a, int $amount): void
    {
        if (! $a->daily_amount_limit && ! $a->monthly_amount_limit && ! $a->daily_count_limit) {
            return;
        }
        $base = Transaction::where('user_id', $user->id)->where('service_id', $service->id)
            ->whereNotIn('status', ['failed', 'expired']);

        if ($a->daily_amount_limit || $a->daily_count_limit) {
            $today = (clone $base)->where('created_at', '>=', now()->startOfDay());
            if ($a->daily_amount_limit && ((int) $today->sum('amount')) + $amount > $a->daily_amount_limit) {
                throw ApiError::make('DAILY_LIMIT_EXCEEDED', 'Daily transaction amount limit reached.', 429);
            }
            if ($a->daily_count_limit && $today->count() >= $a->daily_count_limit) {
                throw ApiError::make('DAILY_COUNT_EXCEEDED', 'Daily transaction count limit reached.', 429);
            }
        }
        if ($a->monthly_amount_limit) {
            $month = (int) (clone $base)->where('created_at', '>=', now()->startOfMonth())->sum('amount');
            if ($month + $amount > $a->monthly_amount_limit) {
                throw ApiError::make('MONTHLY_LIMIT_EXCEEDED', 'Monthly transaction amount limit reached.', 429);
            }
        }
    }
}
