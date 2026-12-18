<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\VerifyTransactionJob;
use App\Models\Transaction;
use App\Services\Payments\PayinService;
use App\Support\ApiError;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Public Pay-in API v1 (merchant server -> MBNPAY). Signed with VerifyApiSignature.
 * Provider-agnostic: merchants never see which bank/PSP processed the payment.
 */
class PayinController extends Controller
{
    public function create(Request $request, PayinService $payins)
    {
        $v = Validator::make($request->all(), [
            'order_id' => 'required|string|max:50|regex:/^[A-Za-z0-9_\-]+$/',
            'amount' => 'required|numeric|min:1|max:10000000',
            'name' => 'required|string|max:100',
            'mobile' => 'required|digits:10',
            'email' => 'required|email|max:150',
            'service' => 'nullable|string|in:upi_intent,dynamic_qr,upi_collect,payment_link',
            'udf' => 'nullable|array|max:5',
        ]);
        if ($v->fails()) {
            throw ApiError::make('VALIDATION_FAILED', $v->errors()->first(), 422, $v->errors()->toArray());
        }
        $data = $v->validated();
        $data['amount_paise'] = Money::toPaise((string) $request->input('amount'));

        $txn = $payins->create($request->user(), $data, $request->attributes->get('api_credential'), 'api', $request->ip());

        return response()->json([
            'status' => 'success',
            'data' => [
                'order_id' => $txn->merchant_order_id,
                'mbnpay_ref' => $txn->txn_ref,
                'amount' => (float) Money::toRupees($txn->amount),
                'payment_url' => $txn->payment_url,
                'qr_string' => $txn->qr_payload,
                'expires_at' => $txn->expires_at?->toIso8601String(),
                'order_status' => 'Order Created',
            ],
        ], 201);
    }

    public function status(Request $request, PayinService $payins)
    {
        $request->validate(['order_id' => 'required|string']);
        $txn = Transaction::with('providerAccount.provider')
            ->where('user_id', $request->user()->id)
            ->where('direction', 'payin')
            ->where('merchant_order_id', $request->input('order_id'))
            ->first();
        if (! $txn) {
            throw ApiError::make('ORDER_NOT_FOUND', 'No order with that order_id.', 404);
        }

        // Live check with the provider for non-final orders (rate-limited by the unique job lock).
        if (in_array($txn->status, ['created', 'pending'], true)) {
            $txn = $payins->verify($txn, 'api');
        } elseif ($txn->status === 'expired') {
            VerifyTransactionJob::dispatch($txn->id, 'api');
        }

        $label = match ($txn->status) {
            'success', 'partially_refunded', 'refunded' => 'Credit',
            'failed', 'expired' => 'Failure',
            'created' => 'Order Created',
            default => 'Initiated',
        };

        return response()->json([
            'status' => 'success',
            'data' => [
                'type' => 'payin',
                'status' => $label,
                'order_id' => $txn->merchant_order_id,
                'mbnpay_ref' => $txn->txn_ref,
                'amount' => (float) Money::toRupees($txn->amount),
                'utr' => $txn->utr,
                'charges' => $txn->status === 'success' ? (float) Money::toRupees($txn->charge + $txn->gst) : null,
                'refunded_amount' => (float) Money::toRupees($txn->refunded_amount),
                'message' => $txn->failure_reason,
                'date' => $txn->updated_at->toDateString(),
                'time' => $txn->updated_at->format('H:i:s'),
            ],
        ]);
    }
}
