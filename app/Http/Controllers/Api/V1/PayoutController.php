<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Payments\TransactionAuthorizer;
use App\Support\ApiError;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Payout API v1. The contract (fields, errors, webhooks) is final so merchants can integrate now;
 * execution is switched off until live payout providers are integrated (MBNPAY_PAYOUTS_ENABLED).
 * The authorizer enforces every control level and returns PAYOUTS_NOT_LIVE while disabled.
 */
class PayoutController extends Controller
{
    public function create(Request $request, TransactionAuthorizer $authorizer)
    {
        $v = Validator::make($request->all(), [
            'externalTxnId' => 'required|string|max:50',
            'amount' => 'required|numeric|min:1',
            'transfer_mode' => 'required|in:IMPS,NEFT,RTGS,UPI',
            'payee_name' => 'required|string|max:100',
            'payee_account' => 'required_unless:transfer_mode,UPI|nullable|string|max:20',
            'payee_ifsc' => 'required_unless:transfer_mode,UPI|nullable|regex:/^[A-Z]{4}0[A-Z0-9]{6}$/',
            'payee_vpa' => 'required_if:transfer_mode,UPI|nullable|string|max:100',
            'payee_acc_type' => 'nullable|in:savings,current',
            'payee_bank_name' => 'nullable|string|max:100',
            'payee_mobile' => 'nullable|digits:10',
        ]);
        if ($v->fails()) {
            throw ApiError::make('VALIDATION_FAILED', $v->errors()->first(), 422, $v->errors()->toArray());
        }
        $service = ['IMPS' => 'imps', 'NEFT' => 'neft', 'RTGS' => 'rtgs', 'UPI' => 'upi_payout'][$request->transfer_mode];
        $authorizer->authorize($request->user(), $service, Money::toPaise((string) $request->amount), 'payout', $request->attributes->get('api_credential'));

        // Reached only when payouts are enabled. See docs/PAYOUTS.md for the implementation plan.
        throw ApiError::make('NOT_IMPLEMENTED', 'Payout execution is not implemented in this build.', 501);
    }

    public function status(Request $request)
    {
        throw ApiError::make('PAYOUTS_NOT_LIVE', 'Payout services are not live yet.', 403);
    }
}
