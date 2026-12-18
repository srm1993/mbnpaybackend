<?php

return [
    'api_base' => env('MBNPAY_API_BASE', 'http://localhost:8000/api/v1'),
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),

    // Max allowed clock skew (seconds) for signed merchant API requests.
    'signature_tolerance' => (int) env('MBNPAY_SIGNATURE_TOLERANCE', 300),

    // Live payouts are a later phase. The architecture is in place but the API refuses payouts until enabled.
    'payouts_enabled' => (bool) env('MBNPAY_PAYOUTS_ENABLED', false),

    'default_gst_percent' => (float) env('MBNPAY_DEFAULT_GST_PERCENT', 18),

    'refund' => [
        'reverse_charges' => (bool) env('MBNPAY_REFUND_REVERSE_CHARGES', false),
        'reverse_commission' => (bool) env('MBNPAY_REFUND_REVERSE_COMMISSION', true),
    ],

    // Pending pay-ins older than this are expired by reconciliation if the provider still reports unpaid.
    'payin_expiry_minutes' => 30,

    // Outgoing merchant webhook retry schedule (seconds after previous attempt).
    'webhook_retry_backoff' => [60, 300, 900, 3600, 21600],

    // Provider adapter registry. Add a provider by writing an adapter class and registering its code here.
    'adapters' => [
        'cashfree' => App\Services\Providers\Adapters\CashfreeAdapter::class,
        'virtupay' => App\Services\Providers\Adapters\VirtuPayAdapter::class,
        'sandbox' => App\Services\Providers\Adapters\SandboxAdapter::class,
    ],

    // Actions that must go through maker-checker approval.
    'maker_checker' => [
        'wallet_adjustment' => true,
        'settlement' => true,
        'refund' => true,
        'balance_hold' => true,
    ],
];
