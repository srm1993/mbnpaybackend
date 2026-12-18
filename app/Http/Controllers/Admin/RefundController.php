<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Refund;
use App\Models\Transaction;
use App\Services\Payments\RefundService;
use App\Support\Money;
use Illuminate\Http\Request;

class RefundController extends Controller
{
    public function index(Request $request)
    {
        $q = Refund::with('transaction:id,txn_ref,merchant_order_id,amount,utr', 'user:id,name,user_code')->orderByDesc('id');
        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }
        return $this->paged($q, $request);
    }

    public function store(Request $request, RefundService $refunds)
    {
        $data = $request->validate(['txn_ref' => 'required|exists:transactions,txn_ref', 'amount' => 'required|numeric|min:0.01', 'reason' => 'required|string|min:5|max:250']);
        $txn = Transaction::where('txn_ref', $data['txn_ref'])->firstOrFail();
        $r = $refunds->request($txn, Money::toPaise((string) $data['amount']), $data['reason'], $request->user());
        return $this->ok($r, 'Refund submitted for approval', 201);
    }
}
