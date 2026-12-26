<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Versioned incentive/commission policy, the per-staff ledger (never deleted — corrections are new rows), its status history and payouts. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('payout_policies', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedInteger('version');
            $t->date('effective_from');
            $t->json('config');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->unique(['company_id', 'version']);
        });

        Schema::create('payouts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('reference', 40)->unique();
            $t->date('period_from')->nullable();
            $t->date('period_to')->nullable();
            $t->string('status', 12)->default('draft');          // draft | authorized | paid
            $t->decimal('total', 12, 2)->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('authorized_by')->nullable();
            $t->unsignedBigInteger('paid_by')->nullable();
            $t->timestamps();
        });

        Schema::create('staff_ledger', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('lead_id')->nullable()->index();
            $t->unsignedBigInteger('student_id')->nullable();    // the contact
            $t->string('role', 12)->nullable();                  // owner | follow_up | closer | receiver
            $t->string('txn_type', 12);                          // credit | debit | reversal | adjustment
            $t->decimal('points', 10, 2)->default(0);
            $t->decimal('amount', 12, 2)->default(0);
            $t->decimal('target_credit', 12, 2)->default(0);       // sale value credited to this person's target
            $t->string('payment_ref', 40)->nullable()->index();   // inst:12 | sale:5 | adm:<lead> — what the entry was earned from
            $t->decimal('base_amount', 12, 2)->default(0);        // the payment / fee the entry was calculated on (refunds scale by it)
            $t->unsignedBigInteger('policy_id')->nullable();
            $t->unsignedInteger('policy_version')->nullable();
            $t->string('mode', 12)->nullable();                  // points | commission | both
            $t->unsignedBigInteger('snapshot_id')->nullable();
            $t->date('txn_date');
            $t->string('status', 12)->default('pending');        // pending | earned | approved | paid | reversed
            $t->unsignedBigInteger('payout_id')->nullable()->index();
            $t->unsignedBigInteger('reverses_id')->nullable()->index();
            $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'txn_date']);
        });

        Schema::create('ledger_status_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('ledger_id')->index();
            $t->string('from_status', 12)->nullable();
            $t->string('to_status', 12);
            $t->unsignedBigInteger('by')->nullable();
            $t->string('note', 255)->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['ledger_status_events', 'staff_ledger', 'payouts', 'payout_policies'] as $tbl) { Schema::dropIfExists($tbl); }
    }
};
