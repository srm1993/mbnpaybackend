<?php

namespace Tests\Unit;

use App\Services\Pricing\PricingCalculator;
use App\Services\Security\RequestSigner;
use App\Support\Money;
use App\Support\Totp;
use PHPUnit\Framework\TestCase;

class PricingCalculatorTest extends TestCase
{
    public function test_money_conversion_is_exact(): void
    {
        $this->assertSame(10050, Money::toPaise('100.5'));
        $this->assertSame(1, Money::toPaise('0.01'));
        $this->assertSame('1019.90', Money::toRupees(101990));
        $this->assertSame(15, Money::percentOf(1000, 1.5));
        $this->expectException(\InvalidArgumentException::class);
        Money::toPaise('1.005');
    }

    public function test_percent_pricing_with_min_charge_gst_and_commission(): void
    {
        $rule = ['charge_type' => 'percent', 'charge_value' => 1.5, 'min_charge' => 200, 'gst_percent' => 18,
            'commission_type' => 'share_of_charge', 'commission_value' => 20, 'provider_cost_type' => 'percent', 'provider_cost_value' => 0.4];

        // ₹1,000 -> 1.5% = ₹15 charge
        $b = PricingCalculator::calculate(100000, $rule);
        $this->assertSame(1500, $b['charge']);
        $this->assertSame(270, $b['gst']);
        $this->assertSame(300, $b['partner_commission']);
        $this->assertSame(400, $b['provider_cost']);
        $this->assertSame(800, $b['platform_revenue']);
        $this->assertSame(100000 - 1500 - 270, $b['net_amount']);

        // ₹100 -> 1.5% = ₹1.50, below ₹2 minimum
        $b = PricingCalculator::calculate(10000, $rule);
        $this->assertSame(200, $b['charge']);
        $this->assertSame(36, $b['gst']);
    }

    public function test_fixed_and_max_charge(): void
    {
        $rule = ['charge_type' => 'percent', 'charge_value' => 2, 'max_charge' => 5000, 'gst_percent' => 18, 'commission_type' => 'fixed', 'commission_value' => 1000000, 'provider_cost_type' => 'fixed', 'provider_cost_value' => 500];
        $b = PricingCalculator::calculate(10000000, $rule); // ₹1,00,000
        $this->assertSame(5000, $b['charge']);
        $this->assertSame(5000, $b['partner_commission'], 'commission is capped at the charge');
    }

    public function test_payout_total_debit(): void
    {
        $rule = ['charge_type' => 'fixed', 'charge_value' => 500, 'gst_percent' => 18, 'commission_type' => 'fixed', 'commission_value' => 0, 'provider_cost_type' => 'fixed', 'provider_cost_value' => 300];
        $b = PricingCalculator::calculate(100000, $rule, 'payout');
        $this->assertSame(100000 + 500 + 90, $b['net_amount']);
    }

    public function test_signature_and_totp(): void
    {
        $sig = RequestSigner::sign('secret', '1700000000', '{"a":1}');
        $this->assertTrue(RequestSigner::verify('secret', '1700000000', '{"a":1}', 'sha256='.$sig));
        $this->assertFalse(RequestSigner::verify('secret', '1700000000', '{"a":2}', $sig));
        $this->assertFalse(RequestSigner::timestampFresh('1700000000', 300, 1700000400));

        // RFC 6238 test vector (SHA1, secret "12345678901234567890", T=59 -> 94287082 -> last 6 digits)
        $this->assertSame('287082', Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59));
    }
}
