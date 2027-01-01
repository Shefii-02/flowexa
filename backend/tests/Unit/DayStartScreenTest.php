<?php

namespace Tests\Unit;

use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Support\DayStartScreen;
use PHPUnit\Framework\TestCase;

/** When the day-start screen opens: the first clock-in of the day and every break-out — nothing else. */
class DayStartScreenTest extends TestCase
{
    private function settings(array $o = []): HrSetting
    {
        return (new HrSetting())->forceFill($o + ['day_start_screen_enabled' => true]);
    }

    public function test_it_is_off_until_hr_switches_it_on(): void
    {
        $off = (new HrSetting())->forceFill(['day_start_screen_enabled' => false]);
        foreach (['clock_in', 'break_end', 'break_start', 'clock_out'] as $e) { $this->assertFalse(DayStartScreen::forEvent($off, $e, true)['show'], $e); }
        $this->assertFalse(DayStartScreen::forEvent(new HrSetting(), 'clock_in', true)['show'], 'a company that never set it');
    }

    public function test_the_first_clock_in_of_the_day_shows_it(): void
    {
        $this->assertSame(['show' => true, 'event' => 'clock_in'], DayStartScreen::forEvent($this->settings(), 'clock_in', true));
    }

    public function test_a_second_clock_in_the_same_day_does_not(): void
    {
        $this->assertFalse(DayStartScreen::forEvent($this->settings(), 'clock_in', false)['show']);
    }

    public function test_every_break_out_shows_it_but_a_break_in_never_does(): void
    {
        $this->assertSame(['show' => true, 'event' => 'break_end'], DayStartScreen::forEvent($this->settings(), 'break_end'));
        $this->assertFalse(DayStartScreen::forEvent($this->settings(), 'break_start')['show']);
        $this->assertFalse(DayStartScreen::forEvent($this->settings(), 'clock_out')['show']);
    }

    public function test_an_unknown_event_never_shows_it(): void
    {
        $this->assertFalse(DayStartScreen::forEvent($this->settings(), 'something_else', true)['show']);
    }

    public function test_config_defaults_to_every_section_and_no_message(): void
    {
        $c = DayStartScreen::config($this->settings());
        $this->assertTrue($c['enabled']);
        $this->assertSame(['attendance', 'today', 'leads', 'target'], $c['sections']);
        $this->assertNull($c['message']);
    }

    public function test_config_keeps_hrs_order_drops_unknown_sections_and_trims_the_message(): void
    {
        $c = DayStartScreen::config($this->settings(['day_start_sections' => ['target', 'bogus', 'today', 'target'], 'day_start_message' => "  Call every lead today!  "]));
        $this->assertSame(['target', 'today'], $c['sections']);
        $this->assertSame('Call every lead today!', $c['message']);
        $this->assertNull(DayStartScreen::config($this->settings(['day_start_message' => '   ']))['message']);
    }

    public function test_an_empty_section_list_means_the_screen_only_shows_the_greeting(): void
    {
        $this->assertSame([], DayStartScreen::config($this->settings(['day_start_sections' => []]))['sections']);
    }
}
