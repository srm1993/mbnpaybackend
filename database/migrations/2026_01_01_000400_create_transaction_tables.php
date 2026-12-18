<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $t) {
            $t->id();
            $t->string('txn_ref')->unique();                  // MBNPAY reference
            $t->foreignId('user_id')->constrained();          // merchant or partner (own business)
            $t->foreignId('partner_id')->nullable()->constrained('users'); // owning partner at time of txn
            $t->string('direction');                          // payin | payout
            $t->foreignId('service_id')->constrained();
            $t->foreignId('provider_account_id')->nullable()->constrained();
            $t->string('merchant_order_id');                  // merchant's own reference (idempotency key)
            $t->string('provider_order_id')->nullable();
            $t->string('provider_payment_id')->nullable();
            $t->string('utr')->nullable();
            $t->bigInteger('amount');                         // paise
            $t->string('currency', 3)->default('INR');
            $t->string('payment_method')->nullable();
            // created | pending | success | failed | expired | under_review | refunded | partially_refunded
            $t->string('status')->default('created');
            $t->string('failure_reason')->nullable();
            $t->json('customer')->nullable();                 // name, mobile, email
            $t->json('beneficiary')->nullable();              // payouts
            $t->text('payment_url')->nullable();
            $t->text('qr_payload')->nullable();

            // Financial breakdown, frozen when the transaction is verified.
            $t->bigInteger('charge')->default(0);
            $t->bigInteger('gst')->default(0);
            $t->bigInteger('partner_commission')->default(0);
            $t->bigInteger('provider_cost')->default(0);
            $t->bigInteger('platform_revenue')->default(0);
            $t->bigInteger('net_amount')->default(0);
            $t->foreignId('pricing_rule_id')->nullable();
            $t->json('pricing_snapshot')->nullable();
            $t->bigInteger('refunded_amount')->default(0);

            $t->string('ip', 45)->nullable();
            $t->string('channel')->default('api');            // api | dashboard | payment_link | qr
            $t->json('meta')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();

            $t->unique(['user_id', 'direction', 'merchant_order_id']);
            $t->index(['status', 'created_at']);
            $t->index(['provider_account_id', 'provider_order_id']);
            $t->index('utr');
        });

        Schema::create('transaction_status_histories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('transaction_id')->constrained()->cascadeOnDelete();
            $t->string('from_status')->nullable();
            $t->string('to_status');
            $t->string('source');                              // api | webhook | reconciliation | admin | system
            $t->string('note')->nullable();
            $t->json('provider_response')->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });

        // Raw inbound provider webhooks. event_key makes processing idempotent.
        Schema::create('provider_webhook_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('provider_id')->constrained();
            $t->string('event_key')->unique();
            $t->boolean('signature_valid')->default(false);
            $t->json('headers')->nullable();
            $t->longText('payload');
            $t->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status')->default('received');         // received | processed | ignored | failed
            $t->text('error')->nullable();
            $t->timestamp('processed_at')->nullable();
            $t->timestamps();
        });

        // Outbound merchant webhooks with retries.
        Schema::create('webhook_deliveries', function (Blueprint $t) {
            $t->id();
            $t->uuid('event_id')->unique();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $t->string('event');                                // payin.success | payin.failed | payout.success ...
            $t->string('url');
            $t->json('payload');
            $t->string('status')->default('pending');           // pending | delivered | failed
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->unsignedSmallInteger('last_status_code')->nullable();
            $t->text('last_response')->nullable();
            $t->timestamp('next_attempt_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['webhook_deliveries', 'provider_webhook_events', 'transaction_status_histories', 'transactions'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
