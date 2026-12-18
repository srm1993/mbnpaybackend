<?php

namespace App\Services\Providers;

use App\Models\ProviderAccount;
use App\Models\Transaction;
use Illuminate\Http\Request;

/**
 * Every bank / PSP integration implements this. The rest of MBNPAY only talks to this interface,
 * so adding a provider = new adapter class + entry in config('mbnpay.adapters').
 */
interface PaymentProviderAdapter
{
    public function setAccount(ProviderAccount $account): static;

    /** Which MBNPAY service codes this adapter can process. */
    public function supportedServices(): array;

    /** Create a pay-in order at the provider (UPI intent / QR / payment link ...). */
    public function createPayin(Transaction $txn): ProviderOrderResult;

    /** Authoritative server-to-server status lookup. Used before ANY balance change. */
    public function fetchPayinStatus(Transaction $txn): ProviderStatusResult;

    /** Verify an inbound webhook's authenticity. */
    public function verifyWebhook(Request $request): bool;

    /**
     * Extract identifiers from an inbound webhook. The payload is only a hint;
     * the transaction is always re-verified with fetchPayinStatus / fetchPayoutStatus.
     * @return array{event_key: string, provider_order_id: ?string, merchant_txn_ref: ?string, type: string}
     */
    public function parseWebhook(Request $request): array;

    public function refund(Transaction $txn, int $amount, string $refundRef, string $reason): ProviderStatusResult;

    /** Status of a refund previously created with refund(). */
    public function fetchRefundStatus(Transaction $txn, string $refundRef): ProviderStatusResult;

    public function createPayout(Transaction $txn): ProviderStatusResult;

    public function fetchPayoutStatus(Transaction $txn): ProviderStatusResult;

    /** Lightweight connectivity / credential check for the admin "Test connection" button. */
    public function healthCheck(): array;
}
