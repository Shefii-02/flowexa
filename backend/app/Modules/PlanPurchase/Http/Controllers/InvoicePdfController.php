<?php

namespace App\Modules\PlanPurchase\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CompanyAddon;
use App\Models\CompanyPlan;
use App\Models\Company;
use App\Models\PaymentOrder;
use App\Support\Modules;
use App\Support\PlanLimits;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Superadmin: a standard tax-invoice PDF for one paid order, with the plan's limits, features and validities on it. */
class InvoicePdfController extends Controller
{
    private const DURATIONS = ['monthly' => '1 month', '3month' => '3 months', '6month' => '6 months', 'yearly' => '12 months', '12month' => '12 months'];

    /** GET superadmin/companies/{company}/invoices/{order}/pdf?gst=1&rate=18 — GST is only shown when gst=1; the paid amount already includes it. */
    public function download(Request $request, Company $company, int $order)
    {
        $v = $this->build($request, $company, $order);
        $html = view('pdf.invoice', $v)->render();

        $opts = new Options(); $opts->set('defaultFont', 'DejaVu Sans'); $opts->set('isRemoteEnabled', false);
        $pdf = new Dompdf($opts);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $v['number'] . '.pdf"',
        ]);
    }

    /** GET superadmin/companies/{company}/invoices/{order}/details — the same figures as the PDF, for the on-screen view. */
    public function details(Request $request, Company $company, int $order)
    {
        $v = $this->build($request, $company, $order);
        $o = $v['order'];
        unset($v['order']);
        return response()->json($v + ['payment' => ['gateway' => $o->gateway, 'method' => $o->method, 'reference' => $o->razorpay_payment_id ?: $o->razorpay_order_id,
            'coupon_code' => $o->coupon_code, 'purpose' => $o->purpose, 'paid_at' => $o->paid_at, 'note' => $o->meta['note'] ?? null]]);
    }

    /** Everything an invoice shows, for one paid order. */
    private function build(Request $request, Company $company, int $order): array
    {
        $o = PaymentOrder::where('company_id', $company->id)->where('status', 'paid')->findOrFail($order);
        $cp = CompanyPlan::with('plan')->where('payment_order_id', $o->id)->first();
        $addons = CompanyAddon::with('addon')->where('payment_order_id', $o->id)->get();
        $plan = $cp?->plan;
        $number = 'INV-' . ($o->paid_at ?? $o->created_at)->format('Ym') . '-' . str_pad((string) $o->id, 5, '0', STR_PAD_LEFT);

        // line items
        $lines = [];
        if ($cp) {
            $lines[] = ['desc' => ($plan?->name ?? 'Plan') . ' plan — ' . ($cp->duration_type === 'custom' && $cp->duration_days ? $cp->duration_days . ' days' : (self::DURATIONS[$cp->duration_type] ?? $cp->duration_type)),
                'period' => $this->period($cp->starts_at, $cp->expires_at), 'amount' => (float) $cp->amount_paid];
        }
        foreach ($addons as $a) {
            $lines[] = ['desc' => 'Add-on: ' . ($a->addon?->name ?? 'Add-on'), 'period' => $this->period($a->starts_at, $a->expires_at), 'amount' => (float) $a->amount_paid];
        }
        if (!$lines) {
            $lines[] = ['desc' => 'Message top-up' . ($o->messages_credit ? ' (' . number_format((int) $o->messages_credit) . ' messages)' : ''), 'period' => '—', 'amount' => (float) $o->amount];
        }

        $total = (float) $o->amount;
        $withGst = $request->boolean('gst', true);
        $gst = $withGst ? (float) ($request->input('rate') ?? (config('billing.gst_percent') ?: 18)) : 0.0;
        $taxable = $gst > 0 ? round($total / (1 + $gst / 100), 2) : $total;

        return [
            'number' => $number, 'order' => $o, 'date' => $o->paid_at ?? $o->created_at,
            'seller' => InvoiceDetailsController::seller(), 'buyer' => $this->buyer($company),
            'lines' => $lines, 'subtotal' => (float) ($o->subtotal ?: $total + (float) $o->discount), 'discount' => (float) $o->discount,
            'total' => $total, 'gst' => $gst, 'taxable' => $taxable, 'taxAmount' => round($total - $taxable, 2),
            'plan' => $plan ? $this->planDetails($company, $plan, $cp) : null,
            'addons' => $addons->map(fn ($a) => ['name' => $a->addon?->name, 'type' => $a->addon?->type, 'period' => $this->period($a->starts_at, $a->expires_at)])->all(),
        ];
    }

    private function period($from, $to): string
    {
        $f = $from ? Carbon::parse($from)->format('d M Y') : null; $t = $to ? Carbon::parse($to)->format('d M Y') : null;
        return $f && $t ? "$f – $t" : ($t ? "until $t" : ($f ? "from $f" : 'one time'));
    }

    /** Bill-to block: the company's own details, plus address / GSTIN if staff saved them under settings.billing. */
    private function buyer(Company $c): array
    {
        $b = (array) ($c->settings['billing'] ?? []);
        $owner = $c->users()->orderBy('id')->first();
        return ['name' => $b['legal_name'] ?? $c->name, 'address' => $b['address'] ?? '', 'gstin' => $b['gstin'] ?? '', 'state' => $b['state'] ?? '',
            'pan' => $b['pan'] ?? '', 'email' => $c->email ?: $owner?->email, 'phone' => ($b['phone'] ?? '') ?: ($c->phone ?: $owner?->phone), 'website' => $c->website, 'company_id' => $c->id];
    }

    /** What the plan gives: limits, features with their validity, and complimentary features with their free periods. */
    private function planDetails(Company $company, $plan, ?CompanyPlan $cp): array
    {
        $cat = collect(Modules::catalog())->keyBy('key');
        $validTo = $cp?->expires_at ? $cp->expires_at->format('d M Y') : 'no expiry';
        $limits = collect(PlanLimits::REGISTRY)->map(fn ($r) => ['label' => $r[0], 'value' => $plan->{$r[2]} ?? null, 'monthly' => $r[3] === 'monthly'])->values()->all();
        $features = collect($plan->enabledModules())->map(fn ($k) => ['label' => $cat[$k]['label'] ?? $k, 'valid' => "until $validTo"])->values()->all();

        $comp = [];
        if (Schema::hasTable('company_complimentary')) {
            $rows = DB::table('company_complimentary')->where('company_id', $company->id)->get()->keyBy('module');
            foreach ($plan->complimentaryMap() as $m => $months) {
                $r = $rows->get($m);
                $comp[] = ['label' => $cat[$m]['label'] ?? $m, 'months' => $months,
                    'valid' => $r ? 'until ' . Carbon::parse($r->expires_at)->format('d M Y') : "$months month" . ($months > 1 ? 's' : '') . ' from first use'];
            }
        }
        return ['name' => $plan->name, 'messages' => $plan->messages_limit, 'limits' => $limits, 'features' => $features, 'complimentary' => $comp, 'valid_to' => $validTo];
    }
}
