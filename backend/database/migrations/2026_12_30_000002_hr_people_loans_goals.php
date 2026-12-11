<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hr_staff_profiles', function (Blueprint $t) {
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->date('probation_ends_on')->nullable();
        });

        Schema::table('staff_personal_details', function (Blueprint $t) {
            $t->string('bank_name', 80)->nullable();
            $t->text('bank_account')->nullable();     // encrypted; only the last 4 digits are ever sent to the browser
            $t->string('bank_ifsc', 20)->nullable();
        });

        Schema::create('hr_loans', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('kind', 10)->default('advance');       // advance | loan
            $t->decimal('amount', 12, 2);
            $t->decimal('monthly_deduction', 12, 2);          // recovered through payroll each month
            $t->decimal('balance', 12, 2);
            $t->string('status', 10)->default('active');      // active | closed
            $t->date('issued_on')->nullable();
            $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('hr_goals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('title', 160);
            $t->text('description')->nullable();
            $t->string('period', 30)->nullable();             // e.g. 2026-Q4
            $t->unsignedTinyInteger('progress')->default(0);  // 0–100
            $t->string('status', 10)->default('open');        // open | done | dropped
            $t->unsignedTinyInteger('rating')->nullable();    // manager's review, 1–5
            $t->text('review_note')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('hr_checklists', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('kind', 12);                           // onboarding | exit
            $t->date('due_on')->nullable();
            $t->json('items');                                // [{label, done}]
            $t->string('status', 10)->default('open');        // open | done
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_checklists');
        Schema::dropIfExists('hr_goals');
        Schema::dropIfExists('hr_loans');
        Schema::table('staff_personal_details', fn (Blueprint $t) => $t->dropColumn(['bank_name', 'bank_account', 'bank_ifsc']));
        Schema::table('hr_staff_profiles', fn (Blueprint $t) => $t->dropColumn(['reporting_manager_id', 'probation_ends_on']));
    }
};
