<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catalogue of services MBNPAY offers (UPI Intent, Dynamic QR, IMPS payout, ...).
        Schema::create('services', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();      // upi_intent, dynamic_qr, payment_link, imps ...
            $t->string('name');
            $t->string('direction');           // payin | payout
            $t->string('category')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('is_live_ready')->default(false); // integration complete & compliant
            $t->timestamps();
        });

        Schema::create('providers', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();      // cashfree | virtupay | sandbox
            $t->string('name');
            $t->string('adapter');             // key into config('mbnpay.adapters')
            $t->boolean('is_active')->default(false);
            $t->string('health')->default('up'); // up | degraded | down
            $t->timestamps();
        });

        Schema::create('provider_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('provider_id')->constrained()->cascadeOnDelete();
            $t->string('label');
            $t->string('environment')->default('sandbox'); // sandbox | production
            $t->text('credentials');           // encrypted JSON: client_id, secret, merchant_id, webhook_secret ...
            $t->string('base_url')->nullable();
            $t->json('settings')->nullable();  // callback urls, auth method, extra options
            $t->boolean('is_active')->default(false);
            $t->bigInteger('daily_limit')->nullable();       // paise
            $t->bigInteger('payout_balance')->default(0);    // last known provider payout balance, paise
            $t->timestamps();
        });

        // Which services each provider account can process, with its own toggle and limits.
        Schema::create('provider_services', function (Blueprint $t) {
            $t->id();
            $t->foreignId('provider_account_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->boolean('is_active')->default(false);
            $t->boolean('is_default')->default(false);
            $t->unsignedInteger('priority')->default(100); // lower = preferred
            $t->unsignedInteger('weight')->default(100);   // for percentage routing
            $t->bigInteger('min_amount')->default(100);    // paise
            $t->bigInteger('max_amount')->default(10000000);
            $t->timestamps();
            $t->unique(['provider_account_id', 'service_id']);
        });

        Schema::create('routing_rules', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->foreignId('service_id')->nullable()->constrained()->cascadeOnDelete();
            // manual | merchant | partner | amount | percentage | priority | cost | success_rate | availability | payout_balance | state
            $t->string('strategy');
            $t->json('conditions')->nullable(); // {user_ids:[], partner_ids:[], min_amount, max_amount, states:[]}
            $t->foreignId('provider_account_id')->nullable()->constrained()->nullOnDelete();
            $t->json('weights')->nullable();     // {provider_account_id: weight}
            $t->unsignedInteger('priority')->default(100);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        // Service assignment per merchant / partner.
        Schema::create('merchant_services', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->string('status')->default('inactive'); // active | inactive | suspended
            $t->foreignId('provider_account_id')->nullable()->constrained()->nullOnDelete(); // pinned provider
            $t->bigInteger('min_amount')->nullable();
            $t->bigInteger('max_amount')->nullable();
            $t->bigInteger('daily_amount_limit')->nullable();
            $t->bigInteger('monthly_amount_limit')->nullable();
            $t->unsignedInteger('daily_count_limit')->nullable();
            $t->string('settlement_cycle')->default('T+1'); // T+0 | T+1 | T+2 | manual
            $t->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'service_id']);
        });

        Schema::create('api_credentials', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('environment')->default('live'); // live | sandbox
            $t->string('key_id')->unique();             // public token id (mbn_live_xxx)
            $t->string('token_hash', 64)->unique();     // sha256 of bearer token
            $t->text('secret');                         // encrypted HMAC secret
            $t->string('status')->default('pending');   // pending | active | suspended | revoked
            $t->boolean('payin_enabled')->default(false);
            $t->boolean('payout_enabled')->default(false);
            $t->json('ip_whitelist')->nullable();
            $t->unsignedInteger('rate_limit_per_minute')->default(120);
            $t->string('payin_webhook_url')->nullable();
            $t->string('payout_webhook_url')->nullable();
            $t->text('webhook_secret')->nullable();     // encrypted
            $t->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('activated_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });

        // Replay protection for signed requests.
        Schema::create('api_nonces', function (Blueprint $t) {
            $t->string('signature', 64)->primary();
            $t->timestamp('created_at');
        });

        Schema::create('api_request_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('method', 8);
            $t->string('path');
            $t->unsignedSmallInteger('status_code');
            $t->string('error_code')->nullable();
            $t->string('ip', 45)->nullable();
            $t->json('request')->nullable();
            $t->json('response')->nullable();
            $t->unsignedInteger('duration_ms')->default(0);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['api_request_logs', 'api_nonces', 'api_credentials', 'merchant_services', 'routing_rules', 'provider_services', 'provider_accounts', 'providers', 'services'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
