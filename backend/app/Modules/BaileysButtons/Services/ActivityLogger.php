<?php

namespace App\Modules\BaileysButtons\Services;

use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use Illuminate\Database\Eloquent\Model;

/** One row per thing that happened in the Flow Chat Button section (flows, surveys, sessions, replies, send failures). */
class ActivityLogger
{
    public function log(int $companyId, string $type, string $summary, ?Model $subject = null, array $meta = [], ?int $userId = null, ?int $numberId = null): void
    {
        BaileysActivityLog::create([
            'company_id'   => $companyId,
            'user_id'      => $userId,
            'number_id'    => $numberId,
            'type'         => $type,
            'summary'      => mb_substr($summary, 0, 500),
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id'   => $subject?->getKey(),
            'meta'         => $meta ?: null,
        ]);
    }
}
