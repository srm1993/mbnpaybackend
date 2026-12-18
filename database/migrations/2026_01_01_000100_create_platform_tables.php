<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_status_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('field');               // status | kyc_status | risk_level
            $t->string('from_value')->nullable();
            $t->string('to_value');
            $t->string('reason');
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('kyc_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('doc_type');            // pan | gst | aadhaar | cin | bank_proof | other
            $t->string('doc_number')->nullable();
            $t->string('file_path');
            $t->string('status')->default('pending'); // pending | approved | rejected
            $t->string('remarks')->nullable();
            $t->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });

        // Settlement / beneficiary bank accounts. user_id NULL = platform's own settlement bank.
        Schema::create('bank_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('purpose')->default('settlement'); // settlement | beneficiary | platform
            $t->string('bank_name');
            $t->string('holder_name');
            $t->text('account_number');        // encrypted
            $t->string('account_last4', 4);
            $t->string('ifsc', 11);
            $t->string('branch')->nullable();
            $t->string('account_type')->default('current');
            $t->boolean('is_verified')->default(false);
            $t->string('status')->default('active');
            $t->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('action');              // e.g. merchant.status.changed
            $t->nullableMorphs('subject');
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->string('reason')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index('action');
        });

        // Maker-checker queue.
        Schema::create('approval_requests', function (Blueprint $t) {
            $t->id();
            $t->string('action');              // wallet_adjustment | settlement | refund | balance_hold ...
            $t->json('payload');
            $t->nullableMorphs('subject');
            $t->string('status')->default('pending'); // pending | approved | rejected | executed | failed
            $t->string('reason');
            $t->foreignId('maker_id')->constrained('users');
            $t->foreignId('checker_id')->nullable()->constrained('users');
            $t->string('checker_remarks')->nullable();
            $t->text('error')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->index(['action', 'status']);
        });

        Schema::create('support_tickets', function (Blueprint $t) {
            $t->id();
            $t->string('ticket_no')->unique();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('subject');
            $t->text('message');
            $t->string('category')->default('general');
            $t->string('priority')->default('normal');
            $t->string('status')->default('open'); // open | in_progress | resolved | closed
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->json('thread')->nullable();
            $t->timestamps();
        });

        Schema::create('announcements', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->text('body');
            $t->string('audience')->default('all'); // all | merchants | partners | user:{id}
            $t->string('level')->default('info');
            $t->foreignId('created_by')->constrained('users');
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->timestamps();
        });

        Schema::create('platform_settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->json('value');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['platform_settings', 'announcements', 'support_tickets', 'approval_requests', 'audit_logs', 'bank_accounts', 'kyc_documents', 'account_status_logs'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
