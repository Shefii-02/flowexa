<?php

namespace App\Modules\PlanPurchase\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Superadmin: the issuer ("our company") details printed on invoices, and each customer company's billing / GST details. */
class InvoiceDetailsController extends Controller
{
    private const GSTIN = '/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    /** Our details: platform_settings row first, .env config as the fallback. */
    public static function seller(): array
    {
        $saved = (array) json_decode((string) DB::table('platform_settings')->where('key', 'invoice_seller')->value('value'), true);
        return array_merge(config('billing.seller'), array_filter($saved, fn ($v) => $v !== null && $v !== ''));
    }

    public function showSeller(): JsonResponse
    {
        return response()->json(['seller' => self::seller(), 'gst_percent' => (float) (config('billing.gst_percent') ?: 18)]);
    }

    public function saveSeller(Request $request): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:150'], 'address' => ['nullable', 'string', 'max:500'], 'state' => ['nullable', 'string', 'max:80'],
            'gstin' => ['nullable', 'string', 'regex:' . self::GSTIN], 'pan' => ['nullable', 'string', 'max:10'],
            'email' => ['nullable', 'email', 'max:150'], 'phone' => ['nullable', 'string', 'max:30'], 'website' => ['nullable', 'string', 'max:150'],
        ]);
        $d['gstin'] = isset($d['gstin']) ? strtoupper($d['gstin']) : null;
        DB::table('platform_settings')->updateOrInsert(['key' => 'invoice_seller'], ['value' => json_encode($d), 'updated_at' => now(), 'created_at' => now()]);
        return response()->json(['message' => 'Company details saved.', 'seller' => self::seller()]);
    }

    public function saveBuyer(Request $request, Company $company): JsonResponse
    {
        $d = $request->validate([
            'legal_name' => ['nullable', 'string', 'max:150'], 'gstin' => ['nullable', 'string', 'regex:' . self::GSTIN], 'pan' => ['nullable', 'string', 'max:10'],
            'address' => ['nullable', 'string', 'max:500'], 'state' => ['nullable', 'string', 'max:80'], 'phone' => ['nullable', 'string', 'max:30'],
        ]);
        $d['gstin'] = isset($d['gstin']) ? strtoupper($d['gstin']) : null;
        $s = (array) $company->settings; $s['billing'] = $d;
        $company->forceFill(['settings' => $s])->save();
        return response()->json(['message' => 'Billing details saved.', 'billing' => $d]);
    }
}
