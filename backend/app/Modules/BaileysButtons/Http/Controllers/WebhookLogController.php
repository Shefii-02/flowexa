<?php

namespace App\Modules\BaileysButtons\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\BaileysButtons\Models\BaileysWebhookLog;
use Illuminate\Http\Request;

class WebhookLogController extends Controller
{
    public function index(Request $r)
    {
        $q = BaileysWebhookLog::where('company_id', $r->user()->company_id)->orderByDesc('id');
        if ($r->filled('number_id')) { $q->where('number_id', (int) $r->input('number_id')); }
        if ($r->filled('outcome')) { $q->where('outcome', $r->input('outcome')); }
        return response()->json($q->paginate(25));
    }
}
