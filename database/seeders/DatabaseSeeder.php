<?php

namespace Database\Seeders;

use App\Models\ApiCredential;
use App\Models\BankAccount;
use App\Models\MerchantService;
use App\Models\Permission;
use App\Models\PlatformSetting;
use App\Models\PricingPlan;
use App\Models\PricingRule;
use App\Models\Provider;
use App\Models\ProviderService;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use App\Services\Ledger\LedgerService;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public const PERMISSIONS = [
        'Dashboard' => ['dashboard.view' => 'View dashboard & analytics'],
        'Accounts' => [
            'users.view' => 'View merchants & partners',
            'users.manage' => 'Create / edit merchants & partners',
            'users.status' => 'Activate, suspend, block accounts',
            'risk.manage' => 'Change risk classification',
        ],
        'KYC' => ['kyc.review' => 'Review KYC documents', 'kyc.approve' => 'Approve / reject KYC'],
        'Services & API' => [
            'services.assign' => 'Assign services to merchants/partners',
            'api.manage' => 'Generate / rotate API credentials',
            'api.activate' => 'Activate / suspend Pay-in & Payout API',
        ],
        'Providers' => ['providers.manage' => 'Manage providers, accounts, routing'],
        'Pricing' => ['pricing.manage' => 'Manage packages, pricing & commissions'],
        'Transactions' => ['transactions.view' => 'View transactions', 'transactions.verify' => 'Re-verify / resend webhooks'],
        'Wallet & Ledger' => [
            'wallet.view' => 'View wallets & ledger',
            'wallet.adjust.initiate' => 'Initiate wallet adjustments (maker)',
            'wallet.adjust.approve' => 'Approve wallet adjustments (checker)',
        ],
        'Settlements' => [
            'settlements.view' => 'View settlements',
            'settlements.initiate' => 'Initiate settlements (maker)',
            'settlements.approve' => 'Approve & complete settlements (checker)',
        ],
        'Refunds & Disputes' => [
            'refunds.view' => 'View refunds',
            'refunds.initiate' => 'Initiate refunds',
            'refunds.approve' => 'Approve refunds (checker)',
            'disputes.manage' => 'Manage disputes',
        ],
        'Administration' => [
            'staff.manage' => 'Manage sub-admins & roles',
            'audit.view' => 'View audit logs',
            'banks.manage' => 'Verify bank accounts',
            'support.manage' => 'Support desk & announcements',
            'settings.manage' => 'Platform settings',
        ],
    ];

    public function run(): void
    {
        $sensitive = ['wallet.adjust.approve', 'settlements.approve', 'refunds.approve', 'api.activate', 'users.status', 'kyc.approve', 'staff.manage', 'providers.manage', 'pricing.manage'];
        foreach (self::PERMISSIONS as $group => $perms) {
            foreach ($perms as $key => $label) {
                Permission::updateOrCreate(['key' => $key], ['group' => $group, 'label' => $label, 'is_sensitive' => in_array($key, $sensitive, true)]);
            }
        }

        $roles = [
            'Super Admin' => ['*'],
            'KYC Officer' => ['dashboard.view', 'users.view', 'kyc.review', 'kyc.approve'],
            'Onboarding Manager' => ['dashboard.view', 'users.view', 'users.manage', 'kyc.review', 'services.assign'],
            'Integration Manager' => ['dashboard.view', 'users.view', 'api.manage', 'api.activate', 'services.assign', 'transactions.view'],
            'Finance Maker' => ['dashboard.view', 'users.view', 'transactions.view', 'wallet.view', 'wallet.adjust.initiate', 'settlements.view', 'settlements.initiate', 'refunds.view', 'refunds.initiate', 'banks.manage'],
            'Finance Checker' => ['dashboard.view', 'users.view', 'transactions.view', 'wallet.view', 'wallet.adjust.approve', 'settlements.view', 'settlements.approve', 'refunds.view', 'refunds.approve'],
            'Support Agent' => ['dashboard.view', 'users.view', 'transactions.view', 'transactions.verify', 'disputes.manage', 'support.manage'],
            'Risk Analyst' => ['dashboard.view', 'users.view', 'users.status', 'risk.manage', 'transactions.view', 'audit.view'],
        ];
        foreach ($roles as $name => $perms) {
            $role = Role::updateOrCreate(['slug' => \Illuminate\Support\Str::slug($name)], ['name' => $name, 'scope' => 'admin', 'is_system' => true]);
            if ($perms !== ['*']) {
                $role->permissions()->sync(Permission::whereIn('key', $perms)->pluck('id'));
            }
        }

        $admin = User::firstOrNew(['email' => 'admin@mbnpay.in']);
        $admin->fill(['user_code' => '900001', 'type' => User::SUPER_ADMIN, 'name' => 'MBN Pay', 'mobile' => '9777646765', 'status' => 'active', 'kyc_status' => 'approved', 'role_id' => Role::where('slug', 'super-admin')->value('id')]);
        $admin->password = env('SEED_ADMIN_PASSWORD', 'ChangeMe@12345');
        $admin->save();

        // ---- Services ----
        $services = [
            ['upi_intent', 'UPI Intent', 'payin', 'upi', true],
            ['dynamic_qr', 'Dynamic QR Code', 'payin', 'upi', true],
            ['static_qr', 'Static QR Code', 'payin', 'upi', false],
            ['upi_collect', 'UPI Collection API', 'payin', 'upi', true],
            ['payment_gateway', 'Payment Gateway', 'payin', 'gateway', false],
            ['payment_link', 'Payment Links', 'payin', 'gateway', true],
            ['payment_page', 'Payment Pages', 'payin', 'gateway', false],
            ['virtual_account', 'Virtual Accounts', 'payin', 'bank', false],
            ['card', 'Card Payments', 'payin', 'gateway', false],
            ['netbanking', 'Net Banking', 'payin', 'gateway', false],
            ['wallet_payment', 'Wallet Payments', 'payin', 'gateway', false],
            ['sound_box', 'Sound Box', 'payin', 'device', false],
            ['invoice', 'Digital Invoicing', 'payin', 'gateway', false],
            ['recurring', 'Recurring Payments', 'payin', 'gateway', false],
            ['imps', 'IMPS Payout', 'payout', 'bank', false],
            ['neft', 'NEFT Payout', 'payout', 'bank', false],
            ['rtgs', 'RTGS Payout', 'payout', 'bank', false],
            ['upi_payout', 'UPI Payout', 'payout', 'upi', false],
            ['bulk_payout', 'Bulk Payouts', 'payout', 'bank', false],
            ['vendor_payment', 'Vendor Payments', 'payout', 'bank', false],
            ['salary', 'Salary Disbursements', 'payout', 'bank', false],
        ];
        foreach ($services as [$code, $name, $dir, $cat, $live]) {
            Service::updateOrCreate(['code' => $code], ['name' => $name, 'direction' => $dir, 'category' => $cat, 'is_active' => true, 'is_live_ready' => $live]);
        }

        // ---- Providers (accounts are created inactive; add real credentials from the admin panel) ----
        $cashfree = Provider::updateOrCreate(['code' => 'cashfree'], ['name' => 'Cashfree', 'adapter' => 'cashfree', 'is_active' => false]);
        $virtupay = Provider::updateOrCreate(['code' => 'virtupay'], ['name' => 'VirtuPay', 'adapter' => 'virtupay', 'is_active' => false]);
        $sandbox = Provider::updateOrCreate(['code' => 'sandbox'], ['name' => 'MBNPAY Sandbox', 'adapter' => 'sandbox', 'is_active' => true]);

        $cashfree->accounts()->firstOrCreate(['label' => 'CASHFREE_PAYIN'], ['environment' => env('CASHFREE_ENV', 'sandbox'), 'credentials' => ['client_id' => env('CASHFREE_CLIENT_ID', ''), 'client_secret' => env('CASHFREE_CLIENT_SECRET', '')], 'settings' => ['api_version' => '2025-01-01', 'upi_channel' => 'link'], 'is_active' => false]);
        $virtupay->accounts()->firstOrCreate(['label' => 'VIRTUPAY_PAYIN'], ['environment' => 'production', 'base_url' => env('VIRTUPAY_BASE_URL') ?: null, 'credentials' => ['api_key' => env('VIRTUPAY_API_KEY', ''), 'api_secret' => env('VIRTUPAY_API_SECRET', '')], 'settings' => [], 'is_active' => false]);
        $sbxAcc = $sandbox->accounts()->firstOrCreate(['label' => 'SANDBOX_PAYIN'], ['environment' => 'sandbox', 'credentials' => ['webhook_secret' => 'sandbox'], 'settings' => ['auto_success_seconds' => 5], 'is_active' => true]);
        foreach (['upi_intent', 'dynamic_qr', 'upi_collect', 'payment_link'] as $code) {
            ProviderService::updateOrCreate(['provider_account_id' => $sbxAcc->id, 'service_id' => Service::where('code', $code)->value('id')], ['is_active' => true, 'is_default' => true, 'priority' => 100]);
        }

        // ---- Default package ----
        $plan = PricingPlan::firstOrCreate(['name' => 'Standard'], ['description' => 'Default merchant pricing', 'created_by' => $admin->id]);
        foreach (['upi_intent', 'dynamic_qr', 'upi_collect', 'payment_link'] as $code) {
            PricingRule::firstOrCreate(
                ['pricing_plan_id' => $plan->id, 'service_id' => Service::where('code', $code)->value('id'), 'slab_min' => 100],
                ['charge_type' => 'percent', 'charge_value' => 1.5, 'min_charge' => 200, 'gst_percent' => 18,
                 'commission_type' => 'share_of_charge', 'commission_value' => 20, 'provider_cost_type' => 'percent', 'provider_cost_value' => 0.4,
                 'effective_from' => now()->subDay(), 'created_by' => $admin->id]
            );
        }

        if (app()->environment('local', 'testing') || env('SEED_DEMO', false)) {
            $this->demo($plan, $sbxAcc->id);
        }
    }

    /** Demo partner + merchant wired to the sandbox provider so the whole flow works out of the box. */
    private function demo(PricingPlan $plan, int $sandboxAccountId): void
    {
        $ledger = app(LedgerService::class);

        $partner = User::firstOrNew(['email' => 'partner@demo.mbnpay.in']);
        $partner->fill(['user_code' => '900002', 'type' => 'partner', 'partner_tier' => 'distributor', 'name' => 'Demo Distributor', 'business_name' => 'Demo Distribution Pvt Ltd', 'mobile' => '9000000002', 'status' => 'active', 'kyc_status' => 'approved', 'pricing_plan_id' => $plan->id]);
        $partner->password = 'Partner@12345';
        $partner->save();
        $ledger->userAccount($partner, 'commission_wallet');
        PlatformSetting::updateOrCreate(['key' => 'partner:'.$partner->id.':allowed_plans'], ['value' => [$plan->id]]);

        $m = User::firstOrNew(['email' => 'merchant@demo.mbnpay.in']);
        $m->fill(['user_code' => '900003', 'type' => 'merchant', 'name' => 'MBN Tech', 'business_name' => 'MBN Tech Store', 'mobile' => '9000000003', 'status' => 'active', 'kyc_status' => 'approved', 'parent_id' => $partner->id, 'pricing_plan_id' => $plan->id]);
        $m->password = 'Merchant@12345';
        $m->save();
        $ledger->userAccount($m, 'payin_wallet');
        $ledger->userAccount($m, 'main_wallet');

        foreach (['upi_intent', 'dynamic_qr', 'payment_link'] as $code) {
            MerchantService::updateOrCreate(['user_id' => $m->id, 'service_id' => Service::where('code', $code)->value('id')], ['status' => 'active', 'settlement_cycle' => 'T+1', 'max_amount' => 10000000]);
        }

        $bank = BankAccount::firstOrNew(['user_id' => $m->id, 'ifsc' => 'HDFC0000001']);
        $bank->fill(['bank_name' => 'HDFC BANK', 'holder_name' => 'MBN TECH', 'purpose' => 'settlement', 'is_verified' => true]);
        $bank->setAccountNumberPlain('50100012345678');
        $bank->save();

        if (! ApiCredential::where('user_id', $m->id)->exists()) {
            $issued = ApiCredential::issue($m, 'sandbox');
            $issued['credential']->update(['status' => 'active', 'payin_enabled' => true, 'ip_whitelist' => ['127.0.0.1', '::1'], 'activated_at' => now()]);
            $this->command?->info('Demo merchant API token:  '.$issued['token']);
            $this->command?->info('Demo merchant API secret: '.$issued['secret']);
        }

        $this->command?->table(['Login', 'Password'], [
            ['admin@mbnpay.in', env('SEED_ADMIN_PASSWORD', 'ChangeMe@12345')],
            ['partner@demo.mbnpay.in', 'Partner@12345'],
            ['merchant@demo.mbnpay.in', 'Merchant@12345'],
        ]);
    }
}
