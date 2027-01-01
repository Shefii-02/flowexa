<?php

namespace App\Modules\SalesTracker\Support;

use App\Modules\SalesTracker\Models\TrackerSheet;
use App\Modules\SalesTracker\Models\TrackerTemplate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TemplateService
{
    private const CUSTOM_TYPES = ['text', 'number', 'money', 'date', 'phone', 'select'];
    private const TOTALS = ['none', 'sum', 'count', 'avg'];

    /**
     * Build the column list for a template. $columns = [{key, label?, total?, dup_key?}] in sheet order (keys come from ColumnCatalogue);
     * $custom = [{label, type, total?, options?}] become `cf_<slug>` columns after them. At least one input column must decide "duplicate".
     */
    public function create(int $companyId, string $name, array $columns, ?string $industry, array $custom, int $userId): TrackerTemplate
    {
        return TrackerTemplate::create(['company_id' => $companyId, 'name' => $name, 'industry' => $industry, 'columns' => $this->build($columns, $custom), 'created_by' => $userId,
            'is_default' => !TrackerTemplate::where('company_id', $companyId)->exists()]);
    }

    public function update(TrackerTemplate $t, string $name, array $columns, ?string $industry, array $custom): TrackerTemplate
    {
        $t->update(['name' => $name, 'industry' => $industry, 'columns' => $this->build($columns, $custom)]);
        return $t;
    }

    /** The company's default template; created from the 16 presets the first time anyone asks. */
    public function default(int $companyId): TrackerTemplate
    {
        return TrackerTemplate::where('company_id', $companyId)->where('is_default', true)->first()
            ?? TrackerTemplate::where('company_id', $companyId)->orderBy('id')->first()?->tap(fn ($t) => $t->update(['is_default' => true]))
            ?? TrackerTemplate::create(['company_id' => $companyId, 'name' => 'Default template', 'columns' => ColumnCatalogue::presets(), 'is_default' => true]);
    }

    public function makeDefault(TrackerTemplate $t): void
    {
        TrackerTemplate::where('company_id', $t->company_id)->update(['is_default' => false]);
        $t->update(['is_default' => true]);
    }

    public function inUse(TrackerTemplate $t): bool
    {
        return TrackerSheet::where('template_id', $t->id)->exists();
    }

    private function build(array $columns, array $custom): array
    {
        $known = ColumnCatalogue::all();
        $out = [];
        // an admin who picks duplicate-key columns explicitly decides them all: a column they left out of that choice is not one
        $explicitDup = collect($columns)->contains(fn ($c) => array_key_exists('dup_key', $c));
        foreach ($columns as $c) {
            $key = (string) ($c['key'] ?? '');
            if (!isset($known[$key])) { $this->fail("Unknown column: {$key}"); }
            if (isset($out[$key])) { $this->fail("Column {$key} is listed twice."); }
            $col = $known[$key];
            if (!empty($c['label'])) { $col['label'] = mb_substr((string) $c['label'], 0, 60); }
            if (isset($c['total']) && in_array($c['total'], self::TOTALS, true)) { $col['total'] = $c['total']; }
            if ($explicitDup) { $col['dup_key'] = (bool) ($c['dup_key'] ?? false); }
            if ($col['computed'] && $col['dup_key']) { $col['dup_key'] = false; }
            $out[$key] = $col;
        }
        foreach ($custom as $f) {
            $label = trim((string) ($f['label'] ?? ''));
            if ($label === '') { $this->fail('A custom field needs a name.'); }
            $type = in_array($f['type'] ?? 'text', self::CUSTOM_TYPES, true) ? ($f['type'] ?? 'text') : 'text';
            $key = 'cf_' . Str::slug($label, '_');
            if (isset($out[$key])) { $this->fail("Custom field “{$label}” is listed twice."); }
            $total = in_array($f['total'] ?? 'none', self::TOTALS, true) ? ($f['total'] ?? 'none') : 'none';
            $out[$key] = ['key' => $key, 'label' => mb_substr($label, 0, 60), 'type' => $type, 'required' => false, 'total' => $total, 'dup_key' => false, 'computed' => false, 'preset' => false]
                + ($type === 'select' ? ['options' => array_values(array_filter(array_map('strval', (array) ($f['options'] ?? [])))) ] : []);
        }
        if (!$out) { $this->fail('Pick at least one column.'); }
        if (!collect($out)->contains(fn ($c) => $c['dup_key'])) { $this->fail('Choose at least one column that decides a duplicate (for example name + product + price).'); }
        return array_values($out);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['columns' => [$message]]);
    }
}
