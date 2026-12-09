<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Lead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /search?q= — the top-bar search: leads and contacts by name or phone. Leads follow the same visibility as the Leads list (own + accessible staff, or all). */
class GlobalSearchController extends Controller
{
    public function __invoke(Request $r): JsonResponse
    {
        $q = trim((string) $r->validate(['q' => 'required|string|min:2|max:60'])['q']);
        $u = auth()->user(); $cid = (int) $u->company_id;
        $digits = preg_replace('/\D+/', '', $q);
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
        $match = function ($w) use ($like, $digits) {
            $w->where('name', 'like', $like)->when(strlen($digits) >= 3, fn ($x) => $x->orWhere('phone', 'like', '%' . $digits . '%'));
        };

        $leads = [];
        if ($u->hasAnyPermission(['leads.view', 'leads.manage'])) {
            $owners = $u->hasPermission('leads.view_all') ? null : $u->leadOwnerIds();
            $leads = Lead::where('company_id', $cid)->when($owners, fn ($x) => $x->whereIn('assigned_to', $owners))
                ->whereHas('contact', fn ($c) => $c->where($match))->with('contact:id,name,phone', 'assignedTo:id,name')->orderByDesc('id')->limit(6)->get()
                ->map(fn ($l) => ['id' => $l->id, 'name' => $l->contact?->name ?: ($l->contact?->phone ?: 'Lead #' . $l->id), 'phone' => $l->contact?->phone, 'stage' => $l->stage, 'owner' => $l->assignedTo?->name])->values();
        }
        $contacts = [];
        if ($u->hasPermission('contacts.view')) {
            $contacts = Contact::where('company_id', $cid)->where($match)->orderByDesc('id')->limit(6)->get(['id', 'name', 'phone'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name ?: $c->phone, 'phone' => $c->phone])->values();
        }
        return response()->json(['leads' => $leads, 'contacts' => $contacts]);
    }
}
