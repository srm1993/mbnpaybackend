<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A pricing rule applies to a plan (package) OR to a single user (override), for one service,
        // optionally one provider, within an amount slab, for an effective date window.
        Schema::create('pricing_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('pricing_plan_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->foreignId('provider_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('payment_method')->nullable();      // upi | card | netbanking ...
            $t->bigInteger('slab_min')->default(0);         // paise, inclusive
            $t->bigInteger('slab_max')->nullable();         // paise, inclusive; null = no cap

            // Merchant charge
            $t->string('charge_type')->default('percent');  // fixed | percent
            $t->decimal('charge_value', 12, 4)->default(0); // paise if fixed, % if percent
            $t->bigInteger('min_charge')->nullable();
            $t->bigInteger('max_charge')->nullable();
            $t->decimal('gst_percent', 5, 2)->default(18);

            // Partner commission (paid out of MBNPAY's charge)
            $t->string('commission_type')->default('percent'); // fixed | percent | share_of_charge
            $t->decimal('commission_value', 12, 4)->default(0);

            // Provider cost (what the PSP charges MBNPAY)
            $t->string('provider_cost_type')->default('percent');
            $t->decimal('provider_cost_value', 12, 4)->default(0);

            $t->timestamp('effective_from')->useCurrent();
            $t->timestamp('effective_to')->nullable();
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['service_id', 'pricing_plan_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_rules');
    }
};
