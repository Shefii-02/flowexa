<?php

namespace App\Modules\BaileysButtons\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use Illuminate\Http\Request;

class ActivityController extends Controller
{
    public function index(Request $r)
    {
        $q = BaileysActivityLog::where('company_id', $r->user()->company_id)->orderByDesc('id');
        if ($r->filled('number_id')) { $q->where('number_id', (int) $r->input('number_id')); }
        if ($r->filled('type')) { $q->where('type', $r->input('type')); }
        if ($r->filled('from')) { $q->where('created_at', '>=', $r->date('from')->startOfDay()); }
        if ($r->filled('to'))   { $q->where('created_at', '<=', $r->date('to')->endOfDay()); }
        return response()->json($q->paginate(25));
    }
}
