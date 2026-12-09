<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Accounts: staff expense claims (receipts → approval → paid through payroll), bank statement lines for reconciliation, monthly budgets. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('acc_expense_claims', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->date('claim_date');
            $t->string('title', 150);
            $t->string('category', 60)->nullable();
            $t->decimal('amount', 12, 2);
            $t->decimal('approved_amount', 12, 2)->nullable();
            $t->text('description')->nullable();
            $t->json('receipts')->nullable();                       // [{path, name, size}] on the private disk
            $t->string('status', 12)->default('pending');           // pending | approved | rejected | paid | cancelled
            $t->unsignedBigInteger('expense_ledger_id')->nullable();   // the books' expense account, chosen on approval
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();
            $t->unsignedBigInteger('payroll_item_id')->nullable()->index();   // the HR payroll line that reimburses it
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });

        Schema::create('acc_bank_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('ledger_id')->index();
            $t->string('batch', 36)->index();
            $t->date('line_date');
            $t->string('description', 500)->nullable();
            $t->string('reference', 120)->nullable();
            $t->decimal('debit', 14, 2)->default(0);                // money out of the bank (withdrawal)
            $t->decimal('credit', 14, 2)->default(0);               // money into the bank (deposit)
            $t->decimal('balance', 14, 2)->nullable();
            $t->string('status', 10)->default('unmatched');         // unmatched | suggested | matched | ignored
            $t->unsignedBigInteger('entry_id')->nullable();         // the book entry it was matched / suggested to
            $t->timestamps();
            $t->index(['company_id', 'ledger_id', 'status']);
        });

        Schema::create('acc_budgets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('ledger_id');
            $t->date('month');                                      // first day of the month
            $t->decimal('amount', 14, 2)->default(0);
            $t->timestamps();
            $t->unique(['company_id', 'ledger_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acc_budgets');
        Schema::dropIfExists('acc_bank_lines');
        Schema::dropIfExists('acc_expense_claims');
    }
};
