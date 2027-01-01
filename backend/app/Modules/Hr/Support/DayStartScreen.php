<?php

namespace App\Modules\Hr\Support;

use App\Modules\Hr\Models\HrSetting;

/**
 * The "Day start" screen opened after the first clock-in of the day and after every break-out. The SERVER decides, so the web app and the phone app
 * behave identically and a second clock-in (or a break-in) can never open it. HR chooses whether it is on, what it shows, and an optional message.
 */
class DayStartScreen
{
    /** What the screen can show, in its default order. */
    public const SECTIONS = ['attendance', 'today', 'leads', 'target'];

    /** @return array{show:bool,event:string} */
    public static function forEvent(HrSetting $settings, string $event, bool $firstClockInOfDay = false): array
    {
        $show = (bool) $settings->day_start_screen_enabled
            && match ($event) { 'clock_in' => $firstClockInOfDay, 'break_end' => true, default => false };

        return ['show' => $show, 'event' => $event];
    }

    /** @return array{enabled:bool,sections:string[],message:?string} */
    public static function config(HrSetting $settings): array
    {
        $raw = $settings->day_start_sections;
        $sections = is_array($raw) ? array_values(array_unique(array_filter($raw, fn ($s) => in_array($s, self::SECTIONS, true)))) : self::SECTIONS;
        $message = trim((string) $settings->day_start_message);

        return ['enabled' => (bool) $settings->day_start_screen_enabled, 'sections' => $sections, 'message' => $message === '' ? null : $message];
    }
}
