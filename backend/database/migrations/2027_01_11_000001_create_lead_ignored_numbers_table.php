<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Numbers that never become a lead (a staff member's own one-to-one chats …). Replaces companies.settings.lead_ignored_numbers. */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('lead_ignored_numbers')) {
            Schema::create('lead_ignored_numbers', function (Blueprint $t) {
                $t->id();
                $t->foreignId('company_id')->constrained()->cascadeOnDelete();
                $t->string('number', 20);          // digits, country code first (919876543210)
                $t->string('tail', 10);            // last 10 digits — what incoming numbers are matched on, whatever the country-code spelling
                $t->string('label', 80)->nullable();
                $t->json('sources')->nullable();   // which lead sources to ignore it on (wa_chat, whatsapp_cloud, instagram …); null = every source
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
                $t->unique(['company_id', 'tail']);
            });
        }

        // carry over the list that lived in the company settings
        foreach (DB::table('companies')->whereNotNull('settings')->get(['id', 'settings']) as $c) {
            $settings = json_decode((string) $c->settings, true) ?: [];
            foreach ((array) ($settings['lead_ignored_numbers'] ?? []) as $r) {
                $n = \App\Support\Phone::normalize(is_array($r) ? ($r['number'] ?? '') : (string) $r);
                if (strlen($n) < 8) { continue; }
                DB::table('lead_ignored_numbers')->insertOrIgnore([
                    'company_id' => $c->id, 'number' => $n, 'tail' => substr($n, -10), 'label' => is_array($r) ? (($r['label'] ?? null) ?: null) : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            if (array_key_exists('lead_ignored_numbers', $settings)) {
                unset($settings['lead_ignored_numbers']);
                DB::table('companies')->where('id', $c->id)->update(['settings' => json_encode($settings)]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_ignored_numbers');
    }
};
