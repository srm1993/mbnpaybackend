<?php

namespace App\Services\Pricing;

use App\Support\Money;

/**
 * Pure calculation of every financial component of a transaction from a pricing rule.
 * No database access - unit testable and deterministic.
 *
 * Rule keys: charge_type, charge_value, min_charge, max_charge, gst_percent,
 *            commission_type, commission_value, provider_cost_type, provider_cost_value
 *
 * Pay-in:  net_merchant = amount - charge - gst
 *          platform_revenue = charge - partner_commission - provider_cost
 * Payout:  total_debit = amount + charge + gst
 */
final class PricingCalculator
{
    public static function calculate(int $amount, array $rule, string $direction = 'payin'): array
    {
        $charge = self::component($amount, $rule['charge_type'] ?? 'percent', (float) ($rule['charge_value'] ?? 0));
        if (isset($rule['min_charge']) && $rule['min_charge'] !== null) {
            $charge = max($charge, (int) $rule['min_charge']);
        }
        if (isset($rule['max_charge']) && $rule['max_charge'] !== null) {
            $charge = min($charge, (int) $rule['max_charge']);
        }

        $gst = Money::percentOf($charge, (float) ($rule['gst_percent'] ?? 0));

        $commissionType = $rule['commission_type'] ?? 'percent';
        $commission = $commissionType === 'share_of_charge'
            ? Money::percentOf($charge, (float) ($rule['commission_value'] ?? 0))
            : self::component($amount, $commissionType, (float) ($rule['commission_value'] ?? 0));

        $providerCost = self::component($amount, $rule['provider_cost_type'] ?? 'percent', (float) ($rule['provider_cost_value'] ?? 0));

        // A partner can never earn more than MBNPAY's charge.
        $commission = min($commission, $charge);

        $platformRevenue = $charge - $commission - $providerCost;

        if ($direction === 'payin') {
            $net = $amount - $charge - $gst;
            if ($net < 0) {
                throw new \DomainException('Charges exceed transaction amount.');
            }
        } else {
            $net = $amount + $charge + $gst; // total debit from wallet
        }

        return [
            'amount' => $amount,
            'charge' => $charge,
            'gst' => $gst,
            'partner_commission' => $commission,
            'provider_cost' => $providerCost,
            'platform_revenue' => $platformRevenue,
            'net_amount' => $net,
        ];
    }

    private static function component(int $amount, string $type, float $value): int
    {
        return match ($type) {
            'fixed' => (int) round($value),          // value already in paise
            'percent' => Money::percentOf($amount, $value),
            default => throw new \InvalidArgumentException("Unknown charge type {$type}"),
        };
    }
}
