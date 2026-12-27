<?php

namespace App\Modules\Review\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Review\Models\ReviewForm;
use App\Modules\Review\Services\ReviewAccess;
use App\Modules\Review\Services\ReviewFormRules;
use App\Modules\Review\Services\ReviewRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The admin's review form: questions, star scales, the message staff send and how long a link lives. Every save is a new version. */
class ReviewFormController extends Controller
{
    public function show(): JsonResponse
    {
        $f = ReviewRequestService::activeForm((int) auth()->user()->company_id);
        return response()->json(['form' => ['version' => $f['version'], 'questions' => $f['questions'], 'message_template' => $f['message_template'], 'expiry_days' => $f['expiry_days']], 'is_default' => $f['version'] === 0]);
    }

    public function update(Request $request): JsonResponse
    {
        $u = auth()->user();
        abort_unless(ReviewAccess::isAdmin($u), 403, 'Only the owner or an admin can change the review form.');
        $d = $request->validate(['questions' => 'required|array', 'message_template' => 'required|string|max:1000', 'expiry_days' => 'required|integer|min:1|max:90']);
        $questions = ReviewFormRules::validateQuestions($d['questions']);
        if (!str_contains($d['message_template'], '{customer}')) { throw ValidationException::withMessages(['message_template' => ['The message must contain {customer} so each customer is greeted by name.']]); }

        $version = DB::transaction(function () use ($u, $d, $questions) {
            $next = (int) ReviewForm::where('company_id', $u->company_id)->max('version') + 1;
            ReviewForm::where('company_id', $u->company_id)->update(['is_active' => false]);
            ReviewForm::create(['company_id' => $u->company_id, 'version' => $next, 'questions' => $questions, 'message_template' => $d['message_template'], 'expiry_days' => $d['expiry_days'], 'is_active' => true, 'created_by' => $u->id]);
            return $next;
        });
        return response()->json(['version' => $version], 201);
    }
}
