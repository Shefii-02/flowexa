<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Who handled a lead and why: temporary cover (with an end date and recall), permanent transfers, and the original owner who never changes. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $t) {
            if (!Schema::hasColumn('leads', 'original_owner_id')) { $t->unsignedBigInteger('original_owner_id')->nullable()->index(); }
        });

        Schema::create('lead_handovers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('original_owner_id')->nullable();
            $t->unsignedBigInteger('from_user_id')->nullable();
            $t->unsignedBigInteger('to_user_id');
            $t->string('type', 12);                              // temporary | permanent
            $t->string('status', 12)->default('active');         // active | recalled | handed_on | completed | superseded | permanent
            $t->string('reason', 40)->nullable();                // staff_on_leave | staff_unavailable | workload | admin_decision | left_company …
            $t->text('notes')->nullable();
            $t->dateTime('starts_at');
            $t->dateTime('ends_at')->nullable();                 // when the cover is due to end (end of that day)
            $t->dateTime('ended_at')->nullable();
            $t->boolean('moved_lead')->default(true);            // false = only the follow-ups moved, the lead stayed with its owner
            $t->json('task_ids')->nullable();                    // the follow-ups handed over
            $t->unsignedBigInteger('parent_id')->nullable();     // the cover this one took over from (A → B → C)
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('ended_by')->nullable();
            $t->timestamps();
            $t->index(['status', 'ends_at']);
        });

        // every lead already has an owner of record: whoever holds it now
        DB::table('leads')->whereNull('original_owner_id')->whereNotNull('assigned_to')->update(['original_owner_id' => DB::raw('assigned_to')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_handovers');
        Schema::table('leads', function (Blueprint $t) {
            if (Schema::hasColumn('leads', 'original_owner_id')) { $t->dropIndex(['original_owner_id']); $t->dropColumn('original_owner_id'); }
        });
    }
};
