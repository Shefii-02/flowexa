<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The channel a contact first came in through (a lead source key: manual, import, wa_chat, website, meta_ads, api …). Set once, never overwritten.
        Schema::table('contacts', function (Blueprint $t) {
            $t->string('source', 30)->nullable()->after('wa_id');
            $t->index(['company_id', 'source']);
        });

        // existing contacts: the source of their earliest lead
        DB::statement("UPDATE contacts c JOIN (SELECT contact_id, MIN(id) mid FROM leads WHERE source IS NOT NULL GROUP BY contact_id) f ON f.contact_id = c.id
            JOIN leads l ON l.id = f.mid SET c.source = l.source WHERE c.source IS NULL");
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $t) {
            $t->dropIndex(['company_id', 'source']);
            $t->dropColumn('source');
        });
    }
};
