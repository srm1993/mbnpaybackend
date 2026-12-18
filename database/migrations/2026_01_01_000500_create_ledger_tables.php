<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every balance in the system is a ledger account. Balances only change through journal entries.
        Schema::create('ledger_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();          // e.g. user:12:payin_wallet, platform:revenue, provider:3:clearing
            $t->string('name');
            $t->string('type');                    // asset | liability | income | expense
            $t->string('purpose');                 // payin_wallet | main_wallet | commission_wallet | revenue | gst_payable | provider_clearing | provider_cost | settlement_payable | suspense
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('provider_account_id')->nullable()->constrained()->cascadeOnDelete();
            $t->bigInteger('balance')->default(0);       // in normal-side terms, paise
            $t->bigInteger('held_balance')->default(0);  // reserved / on hold, part of balance
            $t->boolean('allow_negative')->default(false);
            $t->string('currency', 3)->default('INR');
            $t->timestamps();
        });

        Schema::create('ledger_journals', function (Blueprint $t) {
            $t->id();
            $t->string('journal_ref')->unique();
            $t->string('idempotency_key')->unique();   // prevents double posting (e.g. payin:{txn_id}:success)
            $t->string('event');                       // payin_success | refund | settlement | adjustment | hold ...
            $t->string('description');
            $t->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $t->nullableMorphs('source');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });

        // Immutable lines. No updated_at by design.
        Schema::create('ledger_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('journal_id')->constrained('ledger_journals');
            $t->foreignId('ledger_account_id')->constrained();
            $t->string('direction', 6);                // debit | credit
            $t->bigInteger('amount');                  // paise, always positive
            $t->bigInteger('opening_balance');
            $t->bigInteger('closing_balance');
            $t->string('narration')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['ledger_account_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['ledger_entries', 'ledger_journals', 'ledger_accounts'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
