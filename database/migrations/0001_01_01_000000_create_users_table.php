<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('slug')->unique();
            $t->string('scope')->default('admin'); // admin | merchant | partner
            $t->string('description')->nullable();
            $t->boolean('is_system')->default(false);
            $t->timestamps();
        });

        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();      // e.g. kyc.approve
            $t->string('group');               // e.g. KYC
            $t->string('label');
            $t->boolean('is_sensitive')->default(false);
        });

        Schema::create('permission_role', function (Blueprint $t) {
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $t->primary(['role_id', 'permission_id']);
        });

        // "Packages" in the admin UI.
        Schema::create('pricing_plans', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('description')->nullable();
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('user_code')->unique();           // 900001 style public id
            $t->string('type');                          // super_admin | sub_admin | merchant | partner
            $t->string('partner_tier')->nullable();       // distributor | super_distributor | white_label
            $t->foreignId('role_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('users')->nullOnDelete(); // owning partner
            $t->foreignId('pricing_plan_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name');
            $t->string('business_name')->nullable();
            $t->string('email')->unique();
            $t->string('mobile', 15)->unique();
            $t->string('password');
            $t->string('status')->default('inactive');   // active | inactive | suspended | blocked
            $t->string('kyc_status')->default('pending'); // pending | submitted | approved | rejected
            $t->string('risk_level')->default('low');    // low | medium | high
            $t->string('pan', 10)->nullable();
            $t->string('gstin', 15)->nullable();
            $t->json('address')->nullable();
            $t->json('branding')->nullable();             // white-label: logo, colors, domain
            $t->text('two_factor_secret')->nullable();
            $t->timestamp('two_factor_confirmed_at')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->string('last_login_ip', 45)->nullable();
            $t->rememberToken();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['type', 'status']);
        });

        Schema::create('password_reset_tokens', function (Blueprint $t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        foreach (['sessions', 'password_reset_tokens', 'users', 'pricing_plans', 'permission_role', 'permissions', 'roles'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
