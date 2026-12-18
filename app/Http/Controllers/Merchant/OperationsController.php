<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Dispute;
use App\Models\KycDocument;
use App\Models\Refund;
use App\Models\Settlement;
use App\Models\SupportTicket;
use App\Models\Transaction;
use App\Services\Payments\RefundService;
use App\Services\Payments\SettlementService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Settlements, refunds, disputes, bank accounts, KYC and support for the signed-in merchant/partner. */
class OperationsController extends Controller
{
    // ---- Settlements ----
    public function settlements(Request $request, SettlementService $svc)
    {
        $q = Settlement::where('user_id', $request->user()->id)->with('bankAccount')->orderByDesc('id');
        return response()->json($this->paged($q, $request)->toArray() + ['eligible' => $svc->eligibleAmount($request->user())]);
    }

    public function requestSettlement(Request $request, SettlementService $svc)
    {
        $data = $request->validate(['amount' => 'required|numeric|min:1', 'bank_account_id' => 'required|integer', 'wallet' => 'nullable|in:payin_wallet,commission_wallet']);
        $wallet = $data['wallet'] ?? 'payin_wallet';
        abort_if($wallet === 'commission_wallet' && ! $request->user()->isPartner(), 403);
        return $this->ok($svc->request($request->user(), Money::toPaise((string) $data['amount']), $data['bank_account_id'], $request->user(), $wallet), 'Settlement requested', 201);
    }

    // ---- Refunds ----
    public function refunds(Request $request)
    {
        return $this->paged(Refund::where('user_id', $request->user()->id)->with('transaction:id,txn_ref,merchant_order_id,amount')->orderByDesc('id'), $request);
    }

    public function requestRefund(Request $request, RefundService $refunds)
    {
        $data = $request->validate(['ref' => 'required|string', 'amount' => 'required|numeric|min:0.01', 'reason' => 'required|string|min:5|max:250']);
        $txn = Transaction::where('user_id', $request->user()->id)->where(fn ($q) => $q->where('txn_ref', $data['ref'])->orWhere('merchant_order_id', $data['ref']))->firstOrFail();
        return $this->ok($refunds->request($txn, Money::toPaise((string) $data['amount']), $data['reason'], $request->user()), 'Refund requested', 201);
    }

    // ---- Disputes ----
    public function disputes(Request $request)
    {
        $q = Dispute::where('user_id', $request->user()->id)->with('transaction:id,txn_ref,merchant_order_id,amount')->orderByDesc('id');
        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }
        return $this->paged($q, $request);
    }

    public function raiseDispute(Request $request)
    {
        $data = $request->validate(['ref' => 'required|string', 'type' => 'required|in:not_credited,duplicate,other', 'reason' => 'required|string|max:200', 'description' => 'nullable|string|max:4000', 'documents.*' => 'file|max:5120|mimes:pdf,jpg,jpeg,png']);
        $txn = Transaction::where('user_id', $request->user()->id)->where(fn ($q) => $q->where('txn_ref', $data['ref'])->orWhere('merchant_order_id', $data['ref']))->firstOrFail();
        $docs = collect($request->file('documents', []))->map(fn ($f) => $f->store('disputes/'.$request->user()->id, 'local'))->all();
        $d = Dispute::create([
            'ticket_no' => 'DSP'.now()->format('ymd').Str::upper(Str::random(6)),
            'transaction_id' => $txn->id, 'user_id' => $request->user()->id, 'type' => $data['type'],
            'amount' => $txn->amount, 'reason' => $data['reason'], 'description' => $data['description'] ?? null, 'documents' => $docs,
        ]);
        return $this->ok($d, 'Dispute raised', 201);
    }

    public function disputeMessages(Request $request, Dispute $dispute)
    {
        abort_unless($dispute->user_id === $request->user()->id, 404);
        if ($request->isMethod('post')) {
            $dispute->messages()->create(['user_id' => $request->user()->id, 'message' => $request->validate(['message' => 'required|string|max:4000'])['message']]);
        }
        return $this->ok($dispute->load('messages.user:id,name,type'));
    }

    // ---- Bank accounts (settle-to). New accounts need admin verification. ----
    public function banks(Request $request)
    {
        return $this->ok(BankAccount::where('user_id', $request->user()->id)->get());
    }

    public function addBank(Request $request)
    {
        $data = $request->validate(['bank_name' => 'required|string|max:100', 'holder_name' => 'required|string|max:100', 'account_number' => 'required|digits_between:6,20', 'ifsc' => 'required|regex:/^[A-Z]{4}0[A-Z0-9]{6}$/', 'branch' => 'nullable|string|max:100', 'account_type' => 'in:savings,current']);
        $b = new BankAccount(collect($data)->except('account_number')->all() + ['user_id' => $request->user()->id, 'purpose' => 'settlement', 'is_verified' => false]);
        $b->setAccountNumberPlain($data['account_number']);
        $b->save();
        return $this->ok($b, 'Bank account added. It can be used once verified by MBNPAY.', 201);
    }

    // ---- Profile, KYC & services ----
    public function profile(Request $request)
    {
        $u = $request->user()->load('kycDocuments', 'services.service:id,name,code,direction', 'pricingPlan:id,name');
        return $this->ok($u);
    }

    public function uploadKyc(Request $request)
    {
        $data = $request->validate(['doc_type' => 'required|in:pan,gst,aadhaar,cin,bank_proof,address_proof,other', 'doc_number' => 'nullable|string|max:40', 'file' => 'required|file|max:5120|mimes:pdf,jpg,jpeg,png']);
        $user = $request->user();
        $doc = KycDocument::create([
            'user_id' => $user->id, 'doc_type' => $data['doc_type'], 'doc_number' => $data['doc_number'] ?? null,
            'file_path' => $request->file('file')->store('kyc/'.$user->id, 'local'), 'submitted_by' => $user->id,
        ]);
        if ($user->kyc_status === 'pending' || $user->kyc_status === 'rejected') {
            $user->update(['kyc_status' => 'submitted']);
        }
        return $this->ok($doc, 'Document uploaded', 201);
    }

    // ---- Support ----
    public function tickets(Request $request)
    {
        return $this->paged(SupportTicket::where('user_id', $request->user()->id)->orderByDesc('id'), $request);
    }

    public function openTicket(Request $request)
    {
        $data = $request->validate(['subject' => 'required|string|max:150', 'message' => 'required|string|max:4000', 'category' => 'nullable|string|max:40']);
        return $this->ok(SupportTicket::create($data + ['ticket_no' => 'TKT'.now()->format('ymd').Str::upper(Str::random(5)), 'user_id' => $request->user()->id]), 'Ticket opened', 201);
    }
}
