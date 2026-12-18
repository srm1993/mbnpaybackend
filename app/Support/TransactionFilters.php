<?php

namespace App\Support;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class TransactionFilters
{
    public static function apply(Builder $q, Request $r): Builder
    {
        $from = $r->input('from', now()->toDateString());
        $to = $r->input('to', now()->toDateString());
        $q->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59');

        if ($r->filled('status') && $r->status !== 'all') {
            $q->where('status', $r->status);
        }
        if ($r->filled('direction')) {
            $q->where('direction', $r->direction);
        }
        if ($r->filled('service_id')) {
            $q->where('service_id', $r->service_id);
        }
        if ($r->filled('provider_account_id')) {
            $q->where('provider_account_id', $r->provider_account_id);
        }
        if ($r->filled('user_id')) {
            $q->where('user_id', $r->user_id);
        }
        if ($r->filled('q')) {
            $term = $r->q;
            $q->where(fn ($w) => $w->where('txn_ref', $term)->orWhere('merchant_order_id', $term)
                ->orWhere('utr', $term)->orWhere('provider_order_id', $term));
        }
        return $q->orderByDesc('id');
    }
}
