<?php

namespace App\Http\Controllers;

use App\Jobs\VerifyTransactionJob;
use App\Models\Transaction;
use App\Services\Providers\Adapters\SandboxAdapter;
use App\Support\Money;
use Illuminate\Http\Request;

/** Minimal hosted page: shows the UPI QR / intent button. Sandbox orders get a "Simulate payment" button. */
class HostedPaymentController extends Controller
{
    public function show(Request $request, string $txnRef)
    {
        $txn = Transaction::with('providerAccount.provider', 'user')->where('txn_ref', $txnRef)->firstOrFail();
        $isSandbox = $txn->providerAccount?->provider?->adapter === 'sandbox';

        if ($isSandbox && $request->query('simulate') === 'pay' && in_array($txn->status, ['pending', 'created'], true)) {
            $adapter = $txn->providerAccount->adapter();
            if ($adapter instanceof SandboxAdapter) {
                $adapter->markPaid($txn);
                VerifyTransactionJob::dispatchSync($txn->id, 'webhook');
                $txn->refresh();
            }
        }

        $amount = Money::toRupees($txn->amount);
        $merchant = e($txn->user->business_name ?? $txn->user->name);
        $upi = e((string) $txn->qr_payload);
        $status = e($txn->status);
        $sim = $isSandbox && $txn->status === 'pending' ? '<a class="btn alt" href="?simulate=pay">Simulate successful payment (sandbox)</a>' : '';
        // QR is drawn in the browser (no third-party QR service sees payment data).
        $qr = $upi ? '<div id="qr" style="display:flex;justify-content:center;margin:12px 0"></div><script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script><script>new QRCode(document.getElementById("qr"),{text:'.json_encode((string) $txn->qr_payload).',width:200,height:200})</script>' : '';
        $payBtn = $upi ? '<a class="btn" href="'.$upi.'">Pay with any UPI app</a>' : '';
        $session = $txn->meta['provider']['payment_session_id'] ?? null;
        if (! $upi && $session && $txn->providerAccount->provider->adapter === 'cashfree') {
            $mode = $txn->providerAccount->environment === 'production' ? 'production' : 'sandbox';
            $payBtn = '<button class="btn" style="width:100%;border:0" onclick="go()">Pay now</button><script src="https://sdk.cashfree.com/js/v3/cashfree.js"></script><script>function go(){Cashfree({mode:"'.$mode.'"}).checkout({paymentSessionId:'.json_encode($session).',redirectTarget:"_self"})}</script>';
        }

        return response(<<<HTML
<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Pay {$merchant}</title>
<style>body{font-family:system-ui,sans-serif;background:#0b1640;margin:0;display:grid;place-items:center;min-height:100vh}
.card{background:#fff;border-radius:16px;padding:28px;width:320px;text-align:center}
.amt{font-size:32px;font-weight:700;color:#0b1640}.btn{display:block;margin-top:14px;padding:12px;border-radius:10px;background:#1d4ed8;color:#fff;text-decoration:none;font-weight:600}
.alt{background:#16a34a}.st{margin-top:10px;color:#64748b;font-size:13px}</style></head>
<body><div class="card"><div style="color:#16a34a;font-weight:800;letter-spacing:.5px">MBNPAY</div>
<p>Paying <b>{$merchant}</b></p><div class="amt">₹{$amount}</div>{$qr}
{$payBtn}{$sim}<div class="st">Status: {$status}</div></div></body></html>
HTML);
    }
}
