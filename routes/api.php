<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Api\V1\PayinController;
use App\Http\Controllers\Api\V1\PayoutController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Merchant\DeveloperController;
use App\Http\Controllers\Merchant\OperationsController;
use App\Http\Controllers\Merchant\PortalController;
use App\Http\Controllers\Partner\PartnerController;
use App\Http\Controllers\Webhooks\ProviderWebhookController;
use Illuminate\Support\Facades\Route;

/*
| All routes here are prefixed with /api.
|   /api/v1/*          public signed merchant API (HMAC)
|   /api/webhooks/*    inbound provider callbacks
|   /api/auth/*        dashboard sign-in (Sanctum bearer tokens)
|   /api/admin/*       Super Admin & sub-admins (RBAC permissions)
|   /api/merchant/*    merchant dashboard (partners use it for their own business too)
|   /api/partner/*     partner network dashboard
*/

// ---------------- Public merchant API v1 ----------------
Route::prefix('v1')->middleware('api.signature')->group(function () {
    Route::post('payin/orders', [PayinController::class, 'create']);
    Route::post('payin/status', [PayinController::class, 'status']);
    Route::post('payout/orders', [PayoutController::class, 'create']);
    Route::post('payout/status', [PayoutController::class, 'status']);
});

// ---------------- Provider webhooks ----------------
Route::post('webhooks/provider/{providerCode}/{accountId}', [ProviderWebhookController::class, 'handle'])
    ->whereNumber('accountId')->name('webhooks.provider');

// ---------------- Auth ----------------
Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('password', [AuthController::class, 'changePassword']);
        Route::post('2fa/setup', [AuthController::class, 'setupTwoFactor']);
        Route::post('2fa/confirm', [AuthController::class, 'confirmTwoFactor']);
    });
});

// ---------------- Admin ----------------
Route::prefix('admin')->middleware(['auth:sanctum', 'type:admin', 'throttle:dashboard'])->group(function () {
    Route::get('dashboard', [Admin\DashboardController::class, 'index'])->middleware('permission:dashboard.view');

    Route::middleware('permission:users.view')->group(function () {
        Route::get('users', [Admin\UserController::class, 'index']);
        Route::get('users/{user}', [Admin\UserController::class, 'show']);
        Route::get('users/{user}/services', [Admin\MerchantServiceController::class, 'index']);
    });
    Route::middleware('permission:users.manage')->group(function () {
        Route::post('users', [Admin\UserController::class, 'store']);
        Route::put('users/{user}', [Admin\UserController::class, 'update']);
        Route::post('users/{user}/reset-password', [Admin\UserController::class, 'resetPassword']);
        Route::post('users/{user}/logout-all', [Admin\UserController::class, 'logoutAll']);
    });
    Route::post('users/{user}/status', [Admin\UserController::class, 'changeStatus'])->middleware('permission:users.status');
    Route::post('users/{user}/risk', [Admin\UserController::class, 'changeRisk'])->middleware('permission:risk.manage');

    Route::middleware('permission:kyc.review')->group(function () {
        Route::get('kyc', [Admin\KycController::class, 'queue']);
        Route::get('kyc/users/{user}/documents', [Admin\KycController::class, 'documents']);
        Route::get('kyc/documents/{document}/download', [Admin\KycController::class, 'download']);
        Route::post('kyc/documents/{document}/review', [Admin\KycController::class, 'reviewDocument']);
        Route::post('kyc/users/{user}/decide', [Admin\KycController::class, 'decide'])->middleware('permission:kyc.approve');
    });

    Route::middleware('permission:services.assign')->group(function () {
        Route::post('users/{user}/services', [Admin\MerchantServiceController::class, 'upsert']);
        Route::delete('users/{user}/services/{assignment}', [Admin\MerchantServiceController::class, 'destroy']);
    });

    Route::middleware('permission:api.manage')->group(function () {
        Route::get('api-credentials', [Admin\ApiCredentialController::class, 'index']);
        Route::post('users/{user}/api-credentials', [Admin\ApiCredentialController::class, 'generate']);
        Route::put('api-credentials/{credential}', [Admin\ApiCredentialController::class, 'update'])->middleware('permission:api.activate');
        Route::post('api-credentials/{credential}/rotate', [Admin\ApiCredentialController::class, 'rotate']);
        Route::get('api-logs', [Admin\ApiCredentialController::class, 'logs']);
        Route::get('webhook-logs', [Admin\MiscController::class, 'webhookLogs']);
    });

    Route::middleware('permission:providers.manage')->group(function () {
        Route::get('providers', [Admin\ProviderController::class, 'index']);
        Route::post('providers', [Admin\ProviderController::class, 'store']);
        Route::put('providers/{provider}', [Admin\ProviderController::class, 'update']);
        Route::post('providers/{provider}/accounts', [Admin\ProviderController::class, 'storeAccount']);
        Route::put('provider-accounts/{account}', [Admin\ProviderController::class, 'updateAccount']);
        Route::post('provider-accounts/{account}/test', [Admin\ProviderController::class, 'testAccount']);
        Route::post('provider-accounts/{account}/services', [Admin\ProviderController::class, 'upsertService']);
        Route::post('provider-switch', [Admin\ProviderController::class, 'switchDefault']);
        Route::get('services', [Admin\ProviderController::class, 'services']);
        Route::put('services/{service}', [Admin\ProviderController::class, 'updateService']);
        Route::get('routing-rules', [Admin\RoutingRuleController::class, 'index']);
        Route::post('routing-rules', [Admin\RoutingRuleController::class, 'save']);
        Route::put('routing-rules/{rule}', [Admin\RoutingRuleController::class, 'save']);
        Route::delete('routing-rules/{rule}', [Admin\RoutingRuleController::class, 'destroy']);
        Route::post('routing-rules/simulate', [Admin\RoutingRuleController::class, 'simulate']);
    });

    Route::middleware('permission:pricing.manage')->group(function () {
        Route::get('pricing/plans', [Admin\PricingController::class, 'plans']);
        Route::post('pricing/plans', [Admin\PricingController::class, 'savePlan']);
        Route::put('pricing/plans/{plan}', [Admin\PricingController::class, 'savePlan']);
        Route::post('pricing/plans/{plan}/copy', [Admin\PricingController::class, 'copyPlan']);
        Route::get('pricing/rules', [Admin\PricingController::class, 'rules']);
        Route::post('pricing/rules', [Admin\PricingController::class, 'storeRule']);
        Route::put('pricing/rules/{rule}', [Admin\PricingController::class, 'updateRule']);
        Route::delete('pricing/rules/{rule}', [Admin\PricingController::class, 'deactivateRule']);
        Route::post('pricing/preview', [Admin\PricingController::class, 'preview']);
        Route::post('pricing/calculate', [Admin\PricingController::class, 'calculate']);
    });

    Route::middleware('permission:transactions.view')->group(function () {
        Route::get('transactions', [Admin\TransactionController::class, 'index']);
        Route::get('transactions/export', [Admin\TransactionController::class, 'export']);
        Route::get('transactions/{transaction}', [Admin\TransactionController::class, 'show']);
        Route::post('transactions/{transaction}/verify', [Admin\TransactionController::class, 'verify'])->middleware('permission:transactions.verify');
        Route::post('transactions/{transaction}/webhook', [Admin\TransactionController::class, 'resendWebhook'])->middleware('permission:transactions.verify');
    });

    Route::middleware('permission:wallet.view')->group(function () {
        Route::get('ledger/accounts', [Admin\LedgerController::class, 'accounts']);
        Route::get('ledger/accounts/{account}/statement', [Admin\LedgerController::class, 'statement']);
        Route::get('ledger/user-summary', [Admin\LedgerController::class, 'userSummary']);
    });
    Route::middleware('permission:wallet.adjust.initiate')->group(function () {
        Route::post('wallet/adjustments', [Admin\LedgerController::class, 'requestAdjustment']);
        Route::post('wallet/holds', [Admin\LedgerController::class, 'requestHold']);
    });

    // Anyone with an approve permission sees the queue; the service checks the specific permission.
    Route::get('approvals', [Admin\ApprovalController::class, 'index'])->middleware('permission:wallet.adjust.approve,settlements.approve,refunds.approve,wallet.adjust.initiate');
    Route::post('approvals/{approval}/decide', [Admin\ApprovalController::class, 'decide'])->middleware('permission:wallet.adjust.approve,settlements.approve,refunds.approve');

    Route::middleware('permission:settlements.view')->group(function () {
        Route::get('settlements', [Admin\SettlementController::class, 'index']);
        Route::get('users/{user}/settlement-eligibility', [Admin\SettlementController::class, 'eligible']);
        Route::post('settlements', [Admin\SettlementController::class, 'store'])->middleware('permission:settlements.initiate');
        Route::post('settlements/{settlement}/complete', [Admin\SettlementController::class, 'complete'])->middleware('permission:settlements.approve');
        Route::post('settlements/{settlement}/fail', [Admin\SettlementController::class, 'fail'])->middleware('permission:settlements.approve');
    });

    Route::middleware('permission:refunds.view')->group(function () {
        Route::get('refunds', [Admin\RefundController::class, 'index']);
        Route::post('refunds', [Admin\RefundController::class, 'store'])->middleware('permission:refunds.initiate');
    });

    Route::middleware('permission:disputes.manage')->group(function () {
        Route::get('disputes', [Admin\DisputeController::class, 'index']);
        Route::post('disputes', [Admin\DisputeController::class, 'store']);
        Route::get('disputes/{dispute}', [Admin\DisputeController::class, 'show']);
        Route::put('disputes/{dispute}', [Admin\DisputeController::class, 'update']);
        Route::post('disputes/{dispute}/messages', [Admin\DisputeController::class, 'message']);
    });

    Route::middleware('permission:staff.manage')->group(function () {
        Route::get('staff', [Admin\StaffController::class, 'index']);
        Route::post('staff', [Admin\StaffController::class, 'store']);
        Route::put('staff/{staff}', [Admin\StaffController::class, 'update']);
        Route::get('roles', [Admin\StaffController::class, 'roles']);
        Route::get('permissions', [Admin\StaffController::class, 'permissions']);
        Route::post('roles', [Admin\StaffController::class, 'saveRole']);
        Route::put('roles/{role}', [Admin\StaffController::class, 'saveRole']);
    });

    Route::get('audit-logs', [Admin\MiscController::class, 'audit'])->middleware('permission:audit.view');
    Route::middleware('permission:banks.manage')->group(function () {
        Route::get('bank-accounts', [Admin\MiscController::class, 'banks']);
        Route::post('bank-accounts/platform', [Admin\MiscController::class, 'storePlatformBank']);
        Route::post('bank-accounts/{bank}/verify', [Admin\MiscController::class, 'verifyBank']);
    });
    Route::middleware('permission:support.manage')->group(function () {
        Route::get('tickets', [Admin\MiscController::class, 'tickets']);
        Route::post('tickets/{ticket}', [Admin\MiscController::class, 'replyTicket']);
        Route::get('announcements', [Admin\MiscController::class, 'announcements']);
        Route::post('announcements', [Admin\MiscController::class, 'storeAnnouncement']);
    });
    Route::middleware('permission:settings.manage')->group(function () {
        Route::get('settings', [Admin\MiscController::class, 'settings']);
        Route::put('settings', [Admin\MiscController::class, 'saveSettings']);
    });
});

// ---------------- Merchant (and partner own business) ----------------
Route::prefix('merchant')->middleware(['auth:sanctum', 'type:merchant,partner', 'throttle:dashboard'])->group(function () {
    Route::get('dashboard', [PortalController::class, 'dashboard']);
    Route::get('transactions', [PortalController::class, 'transactions']);
    Route::get('transactions/export', [PortalController::class, 'export']);
    Route::get('transactions/{ref}', [PortalController::class, 'transaction']);
    Route::post('payments', [PortalController::class, 'createPayment']);
    Route::get('wallets', [PortalController::class, 'wallets']);
    Route::get('ledger', [PortalController::class, 'ledger']);

    Route::get('settlements', [OperationsController::class, 'settlements']);
    Route::post('settlements', [OperationsController::class, 'requestSettlement']);
    Route::get('refunds', [OperationsController::class, 'refunds']);
    Route::post('refunds', [OperationsController::class, 'requestRefund']);
    Route::get('disputes', [OperationsController::class, 'disputes']);
    Route::post('disputes', [OperationsController::class, 'raiseDispute']);
    Route::match(['get', 'post'], 'disputes/{dispute}/messages', [OperationsController::class, 'disputeMessages']);
    Route::get('bank-accounts', [OperationsController::class, 'banks']);
    Route::post('bank-accounts', [OperationsController::class, 'addBank']);
    Route::get('profile', [OperationsController::class, 'profile']);
    Route::post('kyc', [OperationsController::class, 'uploadKyc']);
    Route::get('tickets', [OperationsController::class, 'tickets']);
    Route::post('tickets', [OperationsController::class, 'openTicket']);

    Route::get('developer', [DeveloperController::class, 'index']);
    Route::post('developer/keys', [DeveloperController::class, 'requestKeys']);
    Route::put('developer/keys/{credential}', [DeveloperController::class, 'updateSettings']);
    Route::post('developer/keys/{credential}/test-webhook', [DeveloperController::class, 'testWebhook']);
    Route::get('developer/api-logs', [DeveloperController::class, 'apiLogs']);
    Route::get('developer/webhook-logs', [DeveloperController::class, 'webhookLogs']);
});

// ---------------- Partner network ----------------
Route::prefix('partner')->middleware(['auth:sanctum', 'type:partner', 'throttle:dashboard'])->group(function () {
    Route::get('dashboard', [PartnerController::class, 'dashboard']);
    Route::get('merchants', [PartnerController::class, 'merchants']);
    Route::post('merchants', [PartnerController::class, 'onboard']);
    Route::post('merchants/{merchant}/kyc', [PartnerController::class, 'uploadMerchantKyc']);
    Route::post('merchants/{merchant}/service-request', [PartnerController::class, 'requestService']);
    Route::put('merchants/{merchant}/plan', [PartnerController::class, 'setMerchantPlan']);
    Route::get('plans', [PartnerController::class, 'allowedPlans']);
    Route::get('transactions', [PartnerController::class, 'networkTransactions']);
    Route::get('commissions', [PartnerController::class, 'commissionStatement']);
    Route::match(['get', 'put'], 'branding', [PartnerController::class, 'branding']);
});
