<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('acc_settings', function (Blueprint $t) {
            $t->string('gst_filing', 10)->default('monthly');          // monthly | quarterly (QRMP)
            $t->unsignedTinyInteger('gstr1_due_day')->nullable();      // day of the month after the period; null = the standard (11th monthly, 13th quarterly)
            $t->unsignedTinyInteger('gstr3b_due_day')->nullable();     // null = the standard (20th monthly, 22nd quarterly)
            $t->boolean('gst_lock_on_filing')->default(false);         // filing GSTR-3B closes the books up to the end of that period
            $t->string('upi_id', 80)->nullable();                      // printed as a UPI QR on invoices
            $t->decimal('approval_threshold', 14, 2)->nullable();      // vouchers of at least this amount need a second person's approval
        });

        // each GST return per period: when it is due (and any extension), whether and when it was filed
        Schema::create('acc_gst_filings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('return', 10);                                   // GSTR-1 | GSTR-3B
            $t->string('period', 7);                                    // YYYY-MM — the tax month (for quarterly: the quarter's last month)
            $t->date('due_date_override')->nullable();                  // a government extension
            $t->date('filed_on')->nullable();
            $t->string('arn', 40)->nullable();
            $t->unsignedBigInteger('filed_by')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'return', 'period']);
        });

        Schema::create('acc_cheques', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('direction', 10);                                // received | issued
            $t->string('number', 30);
            $t->string('bank_name', 80)->nullable();
            $t->unsignedBigInteger('party_ledger_id')->nullable();
            $t->unsignedBigInteger('bank_ledger_id')->nullable();       // our bank account it is deposited to / drawn on
            $t->decimal('amount', 14, 2);
            $t->date('cheque_date');                                    // after today = post-dated
            $t->string('status', 12)->default('pending');               // pending | deposited | cleared | bounced | cancelled
            $t->unsignedBigInteger('voucher_id')->nullable();           // the receipt / payment booked when it cleared
            $t->string('notes', 255)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status', 'cheque_date']);
        });

        Schema::table('acc_vouchers', function (Blueprint $t) {
            $t->string('approval_status', 10)->default('approved');     // approved | pending | rejected
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
        });

        Schema::create('acc_recurring', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('kind', 12);                                     // sales | purchase | expense
            $t->string('title', 120);
            $t->unsignedBigInteger('party_ledger_id')->nullable();
            $t->json('template');                                       // the voucher payload (items / amount …)
            $t->string('frequency', 10);                                // weekly | monthly | quarterly | yearly
            $t->date('next_date');
            $t->date('end_date')->nullable();
            $t->unsignedBigInteger('last_voucher_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'is_active', 'next_date']);
        });

        // payment reminders waiting for a person's approval before anything is sent
        Schema::create('acc_reminders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('party_ledger_id');
            $t->unsignedBigInteger('voucher_id')->nullable();
            $t->string('channel', 10)->default('whatsapp');
            $t->text('message');
            $t->string('status', 10)->default('pending');               // pending | approved | sent | skipped
            $t->date('suggested_on');
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });

        Schema::create('acc_purchase_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('number', 30);
            $t->date('date');
            $t->date('expected_date')->nullable();
            $t->unsignedBigInteger('party_ledger_id');
            $t->string('status', 12)->default('draft');                 // draft | sent | received | cancelled
            $t->json('items');
            $t->decimal('taxable', 14, 2)->default(0);
            $t->decimal('tax', 14, 2)->default(0);
            $t->decimal('total', 14, 2)->default(0);
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('converted_voucher_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acc_purchase_orders');
        Schema::dropIfExists('acc_reminders');
        Schema::dropIfExists('acc_recurring');
        Schema::table('acc_vouchers', fn (Blueprint $t) => $t->dropColumn(['approval_status', 'approved_by', 'approved_at']));
        Schema::dropIfExists('acc_cheques');
        Schema::dropIfExists('acc_gst_filings');
        Schema::table('acc_settings', fn (Blueprint $t) => $t->dropColumn(['gst_filing', 'gstr1_due_day', 'gstr3b_due_day', 'gst_lock_on_filing', 'upi_id', 'approval_threshold']));
    }
};
