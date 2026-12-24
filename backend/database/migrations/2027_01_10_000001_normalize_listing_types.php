<?php

use App\Models\Listing;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A template's listing_type was free text ("products and service") while the items were saved as "product", so the Catalog page
 * (which filtered on it) showed nothing. Both columns are now one of product | service | property | course.
 */
return new class extends Migration {
    public function up(): void
    {
        $config = (array) config('industry_templates', []);

        if (Schema::hasTable('industry_templates')) {
            foreach (DB::table('industry_templates')->get() as $t) {
                $cfg = $config[$t->key] ?? null;
                $upd = ['listing_type' => $cfg['listing_type'] ?? Listing::normalizeType($t->listing_type)];   // the shipped preset is authoritative for its own key
                // a template emptied by hand gets its preset's fields / questions back
                foreach (['attribute_schema', 'qualification_fields', 'question_flow'] as $col) {
                    $cur = json_decode((string) $t->{$col}, true);
                    if (empty($cur) && !empty($cfg[$col])) { $upd[$col] = json_encode($cfg[$col]); }
                }
                DB::table('industry_templates')->where('id', $t->id)->update($upd);
            }
        }

        if (Schema::hasTable('listings')) {
            $bad = DB::table('listings')->whereNotIn('type', Listing::TYPES)->distinct()->pluck('type');
            foreach ($bad as $raw) {
                DB::table('listings')->where('type', $raw)->update(['type' => Listing::normalizeType($raw)]);
            }
        }
    }

    public function down(): void
    {
        // the old free-text values are not recoverable, and not wanted
    }
};
