<?php

namespace App\Modules\Hr\Support;

use App\Services\FirebasePushService;

/** Fan-out push alerts to whichever admins/managers/team-leads a company has
 *  picked (per-event, in hr_settings.*_notify_user_ids) for late clock-ins,
 *  late/early clock-outs, break overruns, and new leave requests. */
class HrNotifier
{
    public function __construct(private readonly FirebasePushService $push) {}

    /** Where tapping each kind of HR alert leads (the web bell and the app read `action`); a caller can pass its own `action` to override. */
    private const ACTIONS = [
        'hr_late_clock_in' => 'open_attendance_register', 'hr_late_clock_out' => 'open_attendance_register', 'hr_early_clock_out' => 'open_attendance_register',
        'hr_break_overrun' => 'open_attendance_register', 'hr_reopen_request' => 'open_attendance_register', 'hr_reopen_auto_approved' => 'open_attendance_register',
        'hr_regularization' => 'open_attendance_register', 'hr_leave_request' => 'open_leave_requests', 'hr_missing_punch' => 'open_attendance',
    ];

    /** @param array<int>|null $userIds */
    public function notify(?array $userIds, string $type, string $title, string $body, array $data = []): void
    {
        if (isset(self::ACTIONS[$type])) { $data += ['action' => self::ACTIONS[$type]]; }
        foreach (array_unique(array_filter($userIds ?? [])) as $userId) {
            $this->push->sendToUser((int) $userId, $type, $title, $body, $data);
        }
    }
}
