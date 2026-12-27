<?php

namespace App\Modules\Review\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Review\Models\ReviewAnswer;
use App\Modules\Review\Models\ReviewRequest;
use App\Modules\Review\Services\ReviewFormRules;
use App\Services\UserNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The customer's side: no login, one submission per link. Unknown, expired and already-used links all answer the same, so nothing about a customer leaks. */
class PublicReviewController extends Controller
{
    private function gone(): JsonResponse { return response()->json(['message' => 'This link is no longer valid.'], 410); }

    private function open(string $token): ?ReviewRequest
    {
        $r = strlen($token) === 40 ? ReviewRequest::where('token', $token)->first() : null;
        if (!$r || !in_array($r->status, ReviewRequest::OPEN, true)) { return null; }
        if ($r->isExpired()) { $r->update(['status' => 'expired']); return null; }
        return $r;
    }

    public function show(string $token): JsonResponse
    {
        $r = $this->open($token);
        if (!$r) { return $this->gone(); }
        if ($r->status === 'sent') { $r->update(['status' => 'opened', 'opened_at' => now()]); }
        return response()->json(['customer_name' => $r->customer_name, 'course' => $r->course,
            'staff_name' => DB::table('users')->where('id', $r->primary_staff_id)->value('name'), 'questions' => $r->questions]);
    }

    public function submit(Request $request, string $token): JsonResponse
    {
        $r = $this->open($token);
        if (!$r) { return $this->gone(); }
        $answers = ReviewFormRules::validateAnswers($r->questions, (array) $request->input('answers', []));
        $overall = ReviewFormRules::overall($r->questions, $answers);
        $commentKey = collect($r->questions)->firstWhere('type', 'long_text')['key'] ?? null;

        $saved = DB::transaction(function () use ($r, $answers, $overall, $commentKey) {
            $claimed = ReviewRequest::where('id', $r->id)->whereIn('status', ReviewRequest::OPEN)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->update(['status' => 'submitted', 'submitted_at' => now()]);
            if (!$claimed) { return false; }
            ReviewAnswer::create(['review_request_id' => $r->id, 'company_id' => $r->company_id, 'answers' => $answers, 'overall_rating' => $overall, 'comment' => $commentKey ? ($answers[$commentKey] ?? null) : null]);
            return true;
        });
        if (!$saved) { return $this->gone(); }

        $who = $r->customer_name ?: 'A customer';
        UserNotifier::record([(int) $r->primary_staff_id], (int) $r->company_id, 'review_received', 'New customer review', $who . ' reviewed you' . ($overall ? " — {$overall}★" : ''), ['action' => '/reviews']);
        if ($overall !== null && $overall <= 2) {
            $admins = User::where('company_id', $r->company_id)->whereHas('role', fn ($q) => $q->whereIn('name', ['owner', 'admin']))->pluck('id')->all();
            UserNotifier::record($admins, (int) $r->company_id, 'review_low', 'Low customer rating', "{$who} gave {$overall}★", ['action' => '/reviews']);
        }
        return response()->json(['message' => 'Thank you for your review!'], 201);
    }
}
