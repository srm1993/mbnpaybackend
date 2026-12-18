<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json(['app' => 'MBNPAY', 'status' => 'ok']));

// Hosted payment page for UPI intent / QR (used by the sandbox adapter and as a fallback page).
Route::get('/pay/{txnRef}', [App\Http\Controllers\HostedPaymentController::class, 'show'])->name('hosted.pay');
