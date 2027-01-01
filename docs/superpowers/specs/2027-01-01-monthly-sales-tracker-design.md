# Monthly Sales Tracker — design

Status: **approved by the user 2027-01-01 ("you got it … plan and do")**, with the revision below. Not built yet.

## Intent and why
The sales team keeps a monthly sales sheet by hand in Google Sheets. Leads live in the CRM, so numbers are typed twice, duplicates slip in
(two staff entering the same sale), nobody verifies entries, and totals are done by hand. We want the sheet **inside the CRM**, filled
automatically from leads, with duplicate detection, HR/admin verification and live totals — and still mirrored to Google Sheets automatically
for people who want the file.

## Goals
- A **Sales Tracker** section in the Sales Team workspace: one sheet per month, styled like a sheet (sticky header, zebra rows, status chips,
  KPI cards above, totals bar below).
- **Admin manages the format** in a template: pick preset columns, add custom fields, reorder, choose which columns total and which decide
  "duplicate". New months follow the template automatically.
- **Entries arrive automatically** when a lead is created and when it converts, and can also be **added by hand**.
- **Duplicate detection** inside the same month's sheet: same customer + same course + same price is a duplicate **even when a different
  staff member entered it**.
- **Verification** by HR/admin per entry (pending / verified / rejected).
- **Totals calculated live** from the entries (per column, per employee, grand total).
- **Google Sheets auto-sync**, one-way (app → Google), one spreadsheet per month, queued so it never slows or blocks anything.

## Non-goals
- Two-way sync (editing in Google does not flow back; the sheet is a mirror).
- Spreadsheet formulas / free-form cells. Columns are typed; totals are sum / count / average.
- Replacing HR Sales & incentives (`listing_sales`, lead roles). The tracker is a separate record; the Incentive column **reads** the existing incentive figure, it never creates incentives.
- Importing the existing manual Google sheets (possible later).
- Flutter app in v1 (web first; mobile parity afterwards).

## Anti-goals (a failure even if it "works")
- A lead or lead conversion is **never lost or blocked** because of the tracker, the duplicate check or Google.
- A duplicate is **never silently deleted** — it is flagged and a person decides.
- An employee can never see or edit another employee's rows, or verify their own.

## Approaches considered
| | Approach | Verdict |
|---|---|---|
| A | In-app tables are the source of truth | Fast, reliable, lets leads feed it directly |
| B | Google Sheet is the source of truth | Rejected: slow duplicate checks and totals, Google rate limits, verification hard |
| **C** | **A + one-way auto-sync to a Google spreadsheet per month** | **Chosen** — what the user asked for |

## Design

### Data (new tables)
- `sales_tracker_templates` — company_id, name, `columns` JSON, is_default, created_by. One active template per company.
  Column: `{key, label, type (text|number|money|date|select|phone|status|staff|lead), options?, required, total (none|sum|count|avg),
  dup_key (bool), fill_from? (lead field, for auto rows), preset (bool)}`.
  Preset columns offered at template creation: Date, Employee, Customer, Phone, Course/Item, Source, Price, Discount, Paid amount,
  Payment mode, Status (Lead / Converted / Lost), Notes. Admin adds custom fields on top.
- `sales_tracker_sheets` — company_id, month (`YYYY-MM`, unique per company), template_id, `columns` JSON **snapshot** of the template at creation
  (old months keep their layout), google_spreadsheet_id / url / sync_state. Created automatically on the first entry of a month.
  Changing the template affects **future** months; "Update this sheet to the latest template" adds new columns to an existing month and never
  drops data.
- `sales_tracker_entries` — sheet_id, company_id, user_id (the employee), lead_id (nullable), origin (`lead` | `manual`), `data` JSON keyed by
  column key, status, `dup_hash`, `duplicate_of` (entry id), verification (`pending|verified|rejected`, verified_by, verified_at, note),
  google_row (nullable), soft deletes.

### Duplicate rule
`dup_hash` = hash of the normalised values of the template's **dup_key columns** (default: Customer + Course + Price). Normalisation:
trim + lowercase text, phone → last 10 digits, money → 2 decimals. Checked across **all staff** in the same monthly sheet.
- **Manual add:** blocked with a clear message naming the original row and who entered it. HR/admin may "Add anyway".
- **Automatic (lead) rows:** always created, flagged **Duplicate** with a link to the original — HR/admin resolves (mark "not a duplicate" or delete).
- Rejected and deleted rows do not count as the original.

### Lead integration
- On `Lead::created`: upsert a row in the creation month's sheet, status **Lead**, employee = assigned staff. Delayed ~20 s (same pattern as `LeadSheet`)
  so assignment/categorisation land first; a later reassignment updates the employee. Bulk imports (`source = 'import'`) are skipped, as the lead sheet does.
- On a lead moving to a stage of type **won** (`LeadStageService::keysOfType(..., 'won')`): the row becomes **Converted** and is filled from the lead
  (columns with `fill_from`). If the conversion month differs from the creation month, a new **Converted** row is created in the conversion month's
  sheet and the old row is marked "Converted in <month>". Sales belong to the month they closed; the old row carries no price, so totals do not double count.
- Moving to **lost** sets status Lost (no price). Reopening a won lead reverts the Converted row to Lead (never deletes it).

### Totals
Computed on the server from live, non-deleted, non-rejected entries, returned with every list/add/edit response so the UI updates instantly:
per column (sum / count / avg as set on the column), per employee, and grand total. KPI cards: total sales, converted count, open leads, pending verification.

### Verification & permissions
New permissions: `sales_tracker.view` (own rows), `sales_tracker.view_all`, `sales_tracker.manage` (template + Google settings),
`sales_tracker.verify`. Admin and HR (`hr.manage`) get verify + manage by default. Employees add/edit **their own pending** rows only.
Verified rows are locked for employees; HR/admin edits keep the verified state but are logged. Nobody verifies their own entry.

### Google Sheets sync (one-way)
- Company toggle (plan must include `google_sheets_enabled` and a Google account connected — same `options()` check as `LeadSheet`).
- One spreadsheet per month, titled "<Company> — Sales Tracker — Jan 2027", created with the sheet's columns + Entry ID + Verification + Duplicate.
- Queued job per create/update/verify/delete: appends the row, or updates it in place (located by Entry ID; row number cached in `google_row`).
  Deleted entries are marked "Deleted", never removed, so row numbers never shift.
- `GoogleClient` needs a new row-update method (today it only creates and appends).
- A failing or missing Google never blocks a save; a sheet deleted on Google's side is recreated once (as `LeadSheet` does).
  **Resync month** rewrites the whole spreadsheet from the app (idempotent). Edits made in Google are overwritten by the next sync — stated in the UI.

### UI (web, Sales Team workspace)
- **Sales Tracker** menu item → month switcher, KPI cards, the sheet grid, inline **+ Add entry** row, employee filter (HR/admin) and "My sheet" for staff,
  duplicate badge, verified tick, filters by status; totals bar pinned at the bottom.
- **Template** page (admin): tick preset columns, add custom fields, drag to reorder, choose totals per column and which columns define "duplicate",
  Google sync toggle + link to the month's spreadsheet.

## Constraints
- Laravel 12 backend module (`app/Modules/...`), React web frontend, existing `GoogleClient`, queue worker already required by lead sheet (`QUEUE_CONNECTION=database`).
- Migrations must be additive; nothing runs on existing data except creating the first template lazily.

## Left to the builder (marked as my calls)
- Exact mapping of "Course" and "Price" to lead fields when a company has no such field on leads (fallback: editable by the employee on the row before verification).
- Module name/folder, table naming details, permission seeding approach, UI component choices, pagination of very large months.


## Revision 1 — the user's preset columns, industry packs and target tab

### Preset columns (labels corrected)
| # | Key | Label | Type | Notes |
|---|---|---|---|---|
| 1 | `no` | No. | serial | row number, automatic |
| 2 | `date` | Date | date | |
| 3 | `name` | Customer name | text | duplicate key |
| 4 | `mobile` | Mobile no. | phone | |
| 5 | `product` | Product / Course | text | duplicate key |
| 6 | `original_cost` | Original cost | money | duplicate key; total = sum |
| 7 | `paid` | Amount paid | money | total = sum |
| 8 | `payment_type` | Payment type | select: Advance / Part / Full | |
| 9 | `payment_mode` | Payment mode | select: Cash / UPI / Card / Bank transfer / Cheque | |
| 10 | `payment_method` | Payment method | select: On time / Installment | |
| 11 | `balance` | Balance amount | money, **computed** | original cost − paid |
| 12 | `next_amount` | Next installment amount | money | from the lead's installment plan when present |
| 13 | `next_date` | Next payment date | date | from the installment plan when present |
| 14 | `total_due` | Total due | money, **computed** | customer's outstanding across this sheet (same customer + product) |
| 15 | `incentive` | Incentive | money, **computed, read-only** | the staff incentive already worked out by HR rules for this sale |
| 16 | `target_reduced` | Target reduced | money, **computed** | the amount this row counts toward the employee's monthly target (original cost for a converted sale) |

My calls on the words: "type payment / type mode / type method" became **Payment type** (how much: Advance, Part, Full), **Payment mode**
(how: Cash, UPI …) and **Payment method** (when: On time or Installment). "Reduced targets" is read as "how much of the target this sale reduces";
the sheet header also shows **Target · Achieved · Remaining**. Computed columns cannot be typed into.
Lead installments already exist (`InstallmentService`, `lead_installments`): next amount, next date and total due are read from there for lead-linked rows.

### Industry packs (extra columns offered when the admin creates a template)
Choosing an industry pre-ticks its extras; every one can be unticked, renamed or reordered, and admin can still add custom fields.
- **Real estate:** Project / Property, Unit no., Location, Booking amount, Agreement value, Site visit date, Channel partner / Broker, Registration status.
- **Travels:** Destination, Package, Travel date, No. of travellers, Booking reference, Supplier cost, Margin, Visa / ID status.
- **Edu tech:** Course, Batch, Enrollment date, Mode (online / offline), Counsellor, Admission no., Fee plan.
- **Health clinic:** Treatment / Service, Doctor, Appointment date, Patient ID, Visit type, Package / Insurance.
- **E-commerce:** Order no., SKU, Quantity, Discount, Shipping charge, Delivery status, Return / Refund.
- **Construction & infrastructure:** Project / Site, Work type, Quote no., Contract value, Milestone / Stage, Material cost, GST.
- **Marketing companies:** Service, Client / Campaign, Retainer period, Platform, Deliverables, Renewal date.

### Monthly Sales Target tab (company admin)
- A **Monthly Sales Target** tab in the tracker settings: pick a **month**, **choose which template that month uses**, and set each staff member's **target**
  (reuses the existing per-person monthly target, `hr_staff_targets`: a common target or a per-month override). A month with nothing chosen uses the default template.
- The chosen template drives the sheet everyone sees in the **Sales Team workspace** for that month; once a month has entries, its template is locked
  (admin can still "update to latest template", which only adds columns).
- Staff see their own sheet and their own target progress; company admin / HR manage staff entries from the same screen.

### Company admin view and filters
Admin sees every staff member's rows with filters: **staff, team, status (Lead / Converted / Lost), payment method, payment type, verified / pending / rejected,
duplicates only, date range, product** and free-text search on name / mobile. Filters apply to the rows **and** to the totals.

### Dynamic totals (sales, target and related)
Recomputed from the filtered rows on every add / edit / verify, shown in KPI cards and the pinned totals bar:
**Sales (original cost) · Collected (paid) · Balance · Total due · Incentive · Target · Achieved % · Remaining target · Converted count · Leads · Pending verification**,
overall and per staff member (a per-staff summary table below the sheet for admin/HR).
