# Monthly Sales Tracker Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A per-month, template-driven Sales Tracker in the Sales Team workspace, fed automatically from leads, with duplicate detection, HR/admin verification, live totals against targets, and one-way auto-sync to a Google spreadsheet per month.

**Architecture:** A new Laravel module `app/Modules/SalesTracker` (models, services, controllers, jobs) with three tables (templates, monthly sheets, entries). Entries hold typed cells in a JSON `data` column keyed by the sheet's snapshotted column definitions; computed columns and totals are derived on the server and returned with every response. The web app gets a Sales Tracker page (sheet + KPIs + totals) and an admin Template & Monthly Target tab. Google sync reuses `App\Modules\Google\GoogleClient` through a queued job.

**Tech Stack:** Laravel 12 / PHP, MySQL, PHPUnit (`tests/Feature`), queue `database`, React + TypeScript + Tailwind (`frontend/src`), existing `GoogleClient`.

**Spec:** `docs/superpowers/specs/2027-01-01-monthly-sales-tracker-design.md` (incl. "Revision 1").

## Global Constraints

- Month key format `YYYY-MM` (`char(7)`), same as `hr_staff_targets.month`. Targets come from `hr_staff_targets` (row with `month = NULL` is the common target, a `month` row wins).
- Preset column keys exactly: `no, date, name, mobile, product, original_cost, paid, payment_type, payment_mode, payment_method, balance, next_amount, next_date, total_due, incentive, target_reduced`. Select options: payment_type `Advance|Part|Full`; payment_mode `Cash|UPI|Card|Bank transfer|Cheque`; payment_method `On time|Installment`; status `Lead|Converted|Lost`.
- Computed (never typed): `no`, `balance` = original_cost − paid, `total_due` = sum of balances for same customer+product in the sheet, `incentive` (read from existing HR incentive logic, never creates incentives), `target_reduced` = original_cost of a Converted row, else 0.
- Default duplicate key columns: `name` + `product` + `original_cost`; normalise text trim+lowercase, phone last 10 digits, money 2 decimals; checked across all staff in the same sheet; rejected/deleted rows never count as the original.
- Permissions: `sales_tracker.view`, `sales_tracker.view_all`, `sales_tracker.manage`, `sales_tracker.verify`. Nobody verifies their own entry. Employees edit only their own **pending** rows.
- A lead or conversion is never lost or blocked by the tracker, the duplicate check, or Google. Duplicates are flagged, never silently deleted.
- Google: one-way app → Google, one spreadsheet per month, queued, plan needs `google_sheets_enabled` + active `GoogleIntegration`.
- Industry packs: Real estate, Travels, Edu tech, Health clinic, E-commerce, Construction & infrastructure, Marketing companies (extras listed in the spec).
- Migrations additive only; web first (no Flutter).

## Review Focus

1. Lead created with **no assigned staff yet** → row exists with empty employee, is filled when assignment lands; never dropped. (Task 6)
2. Same customer/product/price typed with different phone/case/spacing (`+91 98765 43210` vs `9876543210`, `Ielts ` vs `ielts`) → still a duplicate. (Task 4)
3. Lead converts in a **later month** → new Converted row in that month, old row marked, totals not double-counted. (Task 6)
4. Google disconnected or the spreadsheet deleted → entry still saves; sync switches off or recreates once. (Task 7)
5. Employee tries to verify their own row, edit a verified row, or list another employee's rows → 403 / empty. (Task 5)
6. Blank or zero price, month with no template chosen (uses default), month with zero entries (totals all 0, no divide-by-zero in Achieved %). (Tasks 3, 5)

## File Structure

```
backend/app/Modules/SalesTracker/
  Models/{TrackerTemplate,TrackerSheet,TrackerEntry}.php
  Support/{ColumnCatalogue,TemplateService,SheetService,EntryService,TotalsService,LeadSync,TrackerSheetSync}.php
  Http/Controllers/{TemplateController,SheetController,EntryController}.php
  Jobs/SyncEntryToSheet.php
backend/database/migrations/2027_02_02_000001_create_sales_tracker_tables.php
backend/tests/Feature/SalesTracker/*Test.php
frontend/src/pages/sales-tracker/{SalesTrackerPage,TrackerGrid,TrackerTotals,EntryDrawer,TemplateSettingsPage}.tsx
frontend/src/api/index.ts            (salesTrackerApi)
```

---

### Task 1: Schema, models and column catalogue

**Files:**
- Create: `database/migrations/2027_02_02_000001_create_sales_tracker_tables.php`, the three models, `Support/ColumnCatalogue.php`
- Test: `tests/Feature/SalesTracker/ColumnCatalogueTest.php`

**Interfaces:**
- Produces: `ColumnCatalogue::presets(): array` (16 columns in the order above, each `{key,label,type,options?,required,total,dup_key,computed,preset:true}`); `ColumnCatalogue::industries(): array<string,array{label:string,columns:array}>` keyed `real_estate, travels, edu_tech, health_clinic, ecommerce, construction, marketing`; `ColumnCatalogue::all(): array` keyed by column key.
- Tables: `sales_tracker_settings(company_id unique,google_sync bool default false)`, `sales_tracker_templates(company_id,name,columns json,industry null,is_default,created_by)`, `sales_tracker_sheets(company_id,month char(7),template_id,columns json,google_spreadsheet_id,google_url,sync_state; unique(company_id,month))`, `sales_tracker_entries(sheet_id,company_id,user_id null,lead_id null,origin,data json,status,dup_hash index,duplicate_of null,verification,verified_by,verified_at,verification_note,google_row,softDeletes)`.

- [ ] **Step 1: Write failing test** `test_presets_have_the_sixteen_keys_in_order`, `test_payment_method_options_are_on_time_and_installment`, `test_every_industry_pack_has_unique_keys_not_clashing_with_presets`, `test_default_dup_keys_are_name_product_original_cost`.
- [ ] **Step 2: Run** `php artisan test --filter=ColumnCatalogueTest` — expect FAIL (class missing).
- [ ] **Step 3: Implement** the catalogue (types: `serial,text,phone,date,money,number,select,status,computed`; industry extras from the spec, each `total:'none'` unless money/number where `sum`) and the migration + models (`casts` for JSON, `SoftDeletes` on entries).
- [ ] **Step 4: Run** the test — expect PASS; run `php artisan migrate --pretend` — expect three `create table` statements.
- [ ] **Step 5: Commit** `feat(sales-tracker): schema and column catalogue`.

### Task 2: Templates API and permissions

**Files:** Create `Support/TemplateService.php`, `Http/Controllers/TemplateController.php`; Modify `database/seeders/PermissionsSeeder.php`, `config/access_sections.php`, `routes/api.php`. Test: `TemplateApiTest.php`.

**Interfaces:**
- Consumes: `ColumnCatalogue`.
- Produces: `TemplateService::create(int $companyId, string $name, array $columnKeys, ?string $industry, array $custom, int $userId): TrackerTemplate` (validates keys exist, at least one dup_key column, custom fields get `key = 'cf_'.slug`, types limited to the catalogue types); `::default(int $companyId): TrackerTemplate` (lazily creates a default from the 16 presets); `::update(TrackerTemplate,$payload)`.
- Routes (behind `sales_tracker.manage`): `GET sales-tracker/catalogue`, `GET|POST sales-tracker/templates`, `PUT|DELETE sales-tracker/templates/{id}`, `POST sales-tracker/templates/{id}/default`.

- [ ] **Step 1: Failing tests:** `test_admin_creates_template_from_industry_pack`, `test_template_without_a_duplicate_key_column_is_rejected_422`, `test_default_template_is_created_lazily`, `test_staff_without_manage_gets_403`.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement** service/controller/routes; add the four permissions to `PermissionsSeeder` (group `Sales Tracker`); give `sales_tracker.view` to the `sales` section, and all four to `company_admin`/`hr` in `config/access_sections.php`.
- [ ] **Step 4: Run** the tests — expect PASS.
- [ ] **Step 5: Commit** `feat(sales-tracker): templates api + permissions`.

### Task 3: Monthly sheets and the Monthly Target tab backend

**Files:** Create `Support/SheetService.php`, `Http/Controllers/SheetController.php`. Test: `SheetServiceTest.php`.

**Interfaces:**
- Produces: `SheetService::forMonth(int $companyId, string $month): TrackerSheet` (creates with a **snapshot** of the month's chosen template, else the default); `::chooseTemplate(int $companyId, string $month, int $templateId): TrackerSheet` (throws `DomainException` 422 when the sheet already has entries); `::updateToLatest(TrackerSheet): TrackerSheet` (adds new template columns, never drops); `::targets(int $companyId, string $month): array<int,float>` (user_id → target via `hr_staff_targets`, month row beats NULL row); `::setTarget(int $companyId,int $userId,string $month,float $amount)`.
- Routes: `GET sales-tracker/months/{month}` (sheet + template + targets), `PUT sales-tracker/months/{month}/template`, `POST sales-tracker/months/{month}/update-template`, `PUT sales-tracker/months/{month}/targets/{userId}` (manage).

- [ ] **Step 1: Failing tests:** `test_month_uses_default_template_when_none_chosen`, `test_changing_template_after_entries_exist_is_rejected`, `test_old_month_keeps_its_snapshot_when_template_changes`, `test_update_to_latest_adds_columns_and_keeps_data`, `test_month_specific_target_beats_the_common_target`.
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(sales-tracker): monthly sheets, template choice, targets`.

### Task 4: Entry service — computed columns and duplicate detection

**Files:** Create `Support/EntryService.php`. Test: `EntryServiceTest.php`.

**Interfaces:**
- Consumes: `SheetService::forMonth`, `TrackerSheet->columns`.
- Produces: `EntryService::create(TrackerSheet,int $userId,array $data,string $origin='manual',?int $leadId=null,bool $allowDuplicate=false): TrackerEntry` (manual duplicate → throws `DuplicateEntryException` carrying `$original` entry + its staff name; lead origin always saves and sets `duplicate_of`); `::update(TrackerEntry,array $data,User $actor)`; `::delete(TrackerEntry)`; `::hash(array $columns, array $data): string`; `::withComputed(TrackerSheet): Collection` (fills `no`, `balance`, `total_due`, `target_reduced`, `incentive`).
- Incentive: read via `App\Modules\Hr\Support\SalesService::estimateIncentive(int $companyId, ?int $listingId, float $amount): float` for Converted rows; next_amount/next_date/total_due come from `App\Modules\Lead\Services\InstallmentService` when `lead_id` is set (read it first; fall back to typed values).

- [ ] **Step 1: Failing tests:** `test_same_name_product_price_by_another_staff_is_a_duplicate`, `test_phone_and_case_differences_do_not_hide_a_duplicate` (Review Focus 2), `test_manual_duplicate_throws_and_names_the_original_staff`, `test_admin_can_add_anyway`, `test_lead_origin_duplicate_saves_flagged_not_dropped`, `test_rejected_or_deleted_original_is_not_a_duplicate`, `test_balance_is_cost_minus_paid_and_blank_price_is_zero` (Review Focus 6), `test_total_due_sums_same_customer_product`.
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement** (hash of normalised dup-key values; computed values never stored except `dup_hash`). **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(sales-tracker): entries, computed columns, duplicate detection`.

### Task 5: Entries API, verification, filters and dynamic totals

**Files:** Create `Support/TotalsService.php`, `Http/Controllers/EntryController.php`. Test: `EntryApiTest.php`, `TotalsServiceTest.php`.

**Interfaces:**
- Produces: `TotalsService::for(TrackerSheet,Collection $entries,array $targets): array{grand:array,per_staff:array,columns:array}` where `grand` has exactly `sales,collected,balance,total_due,incentive,target,achieved_pct,remaining_target,converted,leads,pending_verification` (percent is `0` when target is 0; remaining never negative display-wise but returned signed); column totals follow each column's `total` (`sum|count|avg|none`).
- Routes: `GET sales-tracker/months/{month}/entries` (filters `user_id,team,status,payment_method,payment_type,verification,duplicates,from,to,product,q`; totals are computed **from the filtered rows**), `POST .../entries`, `PUT|DELETE sales-tracker/entries/{id}`, `POST sales-tracker/entries/{id}/verify` (`{decision:'verified'|'rejected',note}`, needs `sales_tracker.verify`, 403 when the actor is the entry's own employee), `POST .../not-duplicate`.
- Visibility: without `sales_tracker.view_all` the list is forced to the actor's own rows.

- [ ] **Step 1: Failing tests:** `test_employee_sees_only_own_rows` and `test_employee_cannot_verify_own_entry_403` and `test_employee_cannot_edit_verified_row` (Review Focus 5), `test_totals_follow_the_filters`, `test_achieved_pct_is_zero_when_target_is_zero`, `test_per_staff_table_sums_to_grand`, `test_verify_requires_permission`.
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(sales-tracker): entries api, verification, totals`.

### Task 6: Lead integration

**Files:** Create `Support/LeadSync.php`, `Jobs/SyncLeadToTracker.php`; Modify `app/Providers/AppServiceProvider.php` (beside the existing `Lead::created` hooks, line ~52), the lead stage-change point in `app/Modules/Lead/Repositories/LeadRepository.php` (~line 231, where `stage` is written). Test: `LeadSyncTest.php`.

**Interfaces:**
- Produces: `LeadSync::onCreated(Lead): void` (skips `source='import'`; dispatches the job delayed 20 s; the job upserts one row per lead in the creation month, status Lead, employee = `assigned_to`, filling columns that have `fill_from`); `LeadSync::onStageChanged(Lead,string $fromStage): void` using `LeadStageService::keysOfType($companyId,'won'|'lost')`: won → same-month row becomes Converted; later month → new Converted row in that month and the old row's `data.status` = `Converted in <Mon YYYY>`; lost → Lost; reopen → back to Lead, never deleted.
- Everything wrapped so an exception is logged and swallowed (lead flow never fails).

- [ ] **Step 1: Failing tests:** `test_new_lead_creates_a_lead_row`, `test_lead_without_assignee_still_gets_a_row_and_fills_employee_later` (Review Focus 1), `test_import_leads_are_skipped`, `test_same_month_conversion_updates_the_same_row`, `test_later_month_conversion_adds_row_and_does_not_double_count` (Review Focus 3), `test_tracker_failure_never_breaks_lead_creation`.
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(sales-tracker): lead create + conversion feed`.

### Task 7: Google Sheets auto-sync

**Files:** Modify `app/Modules/Google/GoogleClient.php`; Create `Support/TrackerSheetSync.php`, `Jobs/SyncEntryToSheet.php`; the company toggle lives in `sales_tracker_settings` (created in Task 1). Test: `GoogleSyncTest.php` (fake `GoogleClient`).

**Interfaces:**
- Produces: `GoogleClient::updateRow(GoogleIntegration $i, string $spreadsheetId, int $row, array $values): void` and `::readColumn(...)` only if needed to find rows; `TrackerSheetSync::options(?Company): array` (same shape as `LeadSheet::options`); `::queue(TrackerEntry): void` (called from `EntryService` after create/update/verify/delete, no-op when off); `::resync(TrackerSheet): void` (rewrites the whole spreadsheet, idempotent). Header = sheet columns + `Entry ID, Verification, Duplicate`. Deleted entries become status `Deleted`, rows are never removed. A not-found spreadsheet is recreated once.
- Routes: `GET|PUT sales-tracker/google` (manage), `POST sales-tracker/months/{month}/resync`.

- [ ] **Step 1: Failing tests:** `test_create_appends_a_row_and_stores_google_row`, `test_update_rewrites_that_row_not_a_new_one`, `test_google_failure_does_not_fail_the_save` and `test_disconnected_google_switches_sync_off` and `test_missing_spreadsheet_is_recreated_once` (Review Focus 4), `test_resync_is_idempotent`.
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(sales-tracker): one-way google sheet sync`.

### Task 8: Frontend API and Sales Tracker page

**Files:** Modify `frontend/src/api/index.ts` (add `salesTrackerApi` with typed `TrackerColumn`, `TrackerEntry`, `TrackerTotals`); Create `pages/sales-tracker/{SalesTrackerPage,TrackerGrid,TrackerTotals,EntryDrawer}.tsx`.

**Interfaces:**
- Consumes: the Task 3/5 routes. Produces: default-export `SalesTrackerPage` (month switcher, KPI cards from `grand`, filter bar: staff, status, payment method, payment type, verification, duplicates only, date range, product, search; grid driven by `sheet.columns` with computed columns read-only, status chips, duplicate badge + "Not a duplicate", verified tick, inline **+ Add entry**; pinned totals bar; per-staff summary table for users with `sales_tracker.view_all`; "My sheet" for others). Duplicate error from the API opens a dialog naming the original staff with **Add anyway** only when the user has `sales_tracker.manage`.

- [ ] **Step 1:** Write the API types and functions. **Step 2:** Build the page and components. **Step 3:** Verify `cd frontend && npx tsc --noEmit -p .` prints no errors in `sales-tracker/` or `api/index.ts`. **Step 4:** Commit `feat(sales-tracker): sheet page`.

### Task 9: Template settings and Monthly Target tab (admin)

**Files:** Create `pages/sales-tracker/TemplateSettingsPage.tsx`.

**Interfaces:** Consumes Task 2/3/7 routes. Produces two tabs: **Templates** (pick an industry → pre-ticked extras, tick/untick columns, rename, reorder, add custom fields with type + total, choose duplicate-key columns, Google sync toggle with the month's spreadsheet link and **Resync**) and **Monthly Sales Target** (month picker → choose that month's template, locked with a note once entries exist, "Update to latest template"; table of staff with editable target per month showing the common target as placeholder).

- [ ] **Step 1:** Build the page. **Step 2:** `npx tsc --noEmit -p .` clean for the file. **Step 3:** Commit `feat(sales-tracker): template and monthly target settings`.

### Task 10: Wiring and end-to-end check

**Files:** Modify `frontend/src/App.tsx` (routes `/sales-tracker`, `/sales-tracker/settings`), `frontend/src/components/layout/sidebar/SalesMenu.tsx` and `SalesShortMenu.tsx` (Sales Tracker item; settings link for `sales_tracker.manage`).

- [ ] **Step 1:** Add routes + menu entries gated by `sales_tracker.view`. **Step 2:** `php artisan route:list --path=sales-tracker` lists every route from Tasks 2–7. **Step 3:** `php artisan test --filter=SalesTracker` all PASS; `npx tsc --noEmit -p .` clean for touched files. **Step 4:** Manual pass on a migrated database: create template → set month → add lead → convert → add duplicate → verify → see totals; note anything not run. **Step 5:** Commit `feat(sales-tracker): wire menu and routes`.
