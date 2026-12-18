<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settlements', function (Blueprint $t) {
            $t->id();
            $t->string('settlement_ref')->unique();
            $t->foreignId('user_id')->constrained();
            $t->string('wallet');                       // payin_wallet | commission_wallet
            $t->bigInteger('gross_amount');
            $t->bigInteger('deductions')->default(0);
            $t->bigInteger('net_amount');
            $t->foreignId('bank_account_id')->nullable()->constrained();
            $t->string('cycle')->nullable();            // T+0 | T+1 | manual
            $t->date('period_from')->nullable();
            $t->date('period_to')->nullable();
            // requested | pending_approval | approved | processing | completed | rejected | on_hold | failed
            $t->string('status')->default('requested');
            $t->string('utr')->nullable();
            $t->string('remarks')->nullable();
            $t->foreignId('requested_by')->nullable()->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('refunds', function (Blueprint $t) {
            $t->id();
            $t->string('refund_ref')->unique();
            $t->foreignId('transaction_id')->constrained();
            $t->foreignId('user_id')->constrained();
            $t->bigInteger('amount');
            $t->string('reason');
            // requested | pending_approval | approved | processing | completed | rejected | failed
            $t->string('status')->default('requested');
            $t->string('provider_refund_id')->nullable();
            $t->json('reversal')->nullable();           // charge/commission reversal breakdown
            $t->foreignId('requested_by')->nullable()->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->text('error')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('disputes', function (Blueprint $t) {
            $t->id();
            $t->string('ticket_no')->unique();
            $t->foreignId('transaction_id')->nullable()->constrained();
            $t->foreignId('user_id')->constrained();
            $t->string('type')->default('chargeback');  // chargeback | not_credited | duplicate | other
            $t->bigInteger('amount')->default(0);
            $t->string('reason');
            $t->text('description')->nullable();
            $t->json('documents')->nullable();
            // open | under_review | awaiting_info | resolved_merchant | resolved_customer | closed
            $t->string('status')->default('open');
            $t->boolean('funds_held')->default(false);
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->text('resolution')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
        });

        Schema::create('dispute_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dispute_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->text('message');
            $t->json('attachments')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['dispute_messages', 'disputes', 'refunds', 'settlements'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
