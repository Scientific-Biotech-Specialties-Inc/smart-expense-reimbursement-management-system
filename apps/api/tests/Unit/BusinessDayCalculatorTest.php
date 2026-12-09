<?php

namespace Tests\Unit;

use App\Modules\Shared\Services\BusinessDayCalculator;
use Carbon\Carbon;
use Tests\TestCase;

class BusinessDayCalculatorTest extends TestCase
{
    public function test_add_business_days_skips_weekends_and_configured_holidays(): void
    {
        config(['serms_holidays.dates' => ['2026-12-25']]);
        $calculator = new BusinessDayCalculator();

        // Thursday Dec 24, 2026 10:00 -> +3 business days skips Dec 25 (holiday), Dec 26 (Sat), Dec 27 (Sun)
        $start = Carbon::parse('2026-12-24 10:00:00', 'Asia/Manila');
        $due = $calculator->addBusinessDays($start, 3);

        $this->assertSame('2026-12-30 10:00:00', $due->format('Y-m-d H:i:s'));
    }

    public function test_count_elapsed_business_days_excludes_weekends_and_holidays(): void
    {
        config(['serms_holidays.dates' => ['2026-12-25']]);
        $calculator = new BusinessDayCalculator();

        $start = Carbon::parse('2026-12-24 09:00:00', 'Asia/Manila');
        $end = Carbon::parse('2026-12-29 09:00:00', 'Asia/Manila');

        // Dec 28 (Mon) and Dec 29 (Tue) = 2 business days
        $this->assertSame(2, $calculator->countElapsedBusinessDays($start, $end));
    }

    public function test_pause_and_resume_preserves_remaining_business_seconds(): void
    {
        config(['serms_holidays.dates' => []]);
        $calculator = new BusinessDayCalculator();

        $disbursed = Carbon::parse('2026-12-07 09:00:00', 'Asia/Manila'); // Mon
        $due = $calculator->addBusinessDays($disbursed, 3); // Thu Dec 10 09:00
        $pausedAt = Carbon::parse('2026-12-08 09:00:00', 'Asia/Manila'); // Tue (2 business days left)

        $remaining = $calculator->remainingBusinessSeconds($pausedAt, $due);
        $this->assertSame(2 * 86400, $remaining);

        $resumedAt = Carbon::parse('2026-12-11 09:00:00', 'Asia/Manila'); // Fri -> +2 business days skips Sat/Sun -> Tue Dec 15
        $newDue = $calculator->resumeDueDate($resumedAt, $remaining);
        $this->assertSame('2026-12-15 09:00:00', $newDue->format('Y-m-d H:i:s'));
    }

    public function test_is_business_day_checks_weekends_holidays_and_manila_timezone(): void
    {
        config([
            'serms_holidays.timezone' => 'Asia/Manila',
            'serms_holidays.dates' => ['2026-12-25'],
        ]);
        $calculator = new BusinessDayCalculator();

        $this->assertTrue($calculator->isBusinessDay(Carbon::parse('2026-12-24 12:00:00', 'Asia/Manila')));
        $this->assertFalse($calculator->isBusinessDay(Carbon::parse('2026-12-25 12:00:00', 'Asia/Manila')));
        $this->assertFalse($calculator->isBusinessDay(Carbon::parse('2026-12-26 12:00:00', 'Asia/Manila')));
        // 2026-12-24 18:00:00 UTC is 2026-12-25 02:00:00 Asia/Manila (holiday)
        $this->assertFalse($calculator->isBusinessDay(Carbon::parse('2026-12-24 18:00:00', 'UTC')));
    }

    public function test_remaining_and_resume_handle_utc_inputs_using_manila_day_boundaries_and_zero_bounds(): void
    {
        config([
            'serms_holidays.timezone' => 'Asia/Manila',
            'serms_holidays.dates' => [],
        ]);
        $calculator = new BusinessDayCalculator();

        // Sat Dec 12 04:00 PHT (= Fri Dec 11 20:00 UTC) to Mon Dec 14 09:00 PHT (= Mon Dec 14 01:00 UTC)
        // Business time is strictly Mon Dec 14 00:00..09:00 PHT = 9 hours = 32400s
        $pausedAtUtc = Carbon::parse('2026-12-11 20:00:00', 'UTC');
        $dueAtUtc = Carbon::parse('2026-12-14 01:00:00', 'UTC');

        $remaining = $calculator->remainingBusinessSeconds($pausedAtUtc, $dueAtUtc);
        $this->assertSame(9 * 3600, $remaining);

        // Resuming on Sat Dec 12 04:00 PHT (= Fri Dec 11 20:00 UTC) with 9 hours left -> Mon Dec 14 09:00 PHT (= 01:00 UTC)
        $resumed = $calculator->resumeDueDate($pausedAtUtc, $remaining);
        $this->assertSame('2026-12-14 01:00:00', $resumed->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'));

        // Zero / past boundaries
        $this->assertSame(0, $calculator->remainingBusinessSeconds($dueAtUtc, $pausedAtUtc));
        $this->assertSame(0, $calculator->countElapsedBusinessDays($dueAtUtc, $pausedAtUtc));
        $this->assertSame(
            $pausedAtUtc->format('Y-m-d H:i:s'),
            $calculator->resumeDueDate($pausedAtUtc, 0)->format('Y-m-d H:i:s')
        );
    }

    public function test_loads_default_serms_holidays_config(): void
    {
        $calculator = new BusinessDayCalculator();

        $this->assertSame('Asia/Manila', config('serms_holidays.timezone'));
        $this->assertContains('2026-12-25', config('serms_holidays.dates'));
        $this->assertFalse($calculator->isBusinessDay(Carbon::parse('2026-12-08 10:00:00', 'Asia/Manila')));
        $this->assertTrue($calculator->isBusinessDay(Carbon::parse('2026-12-09 10:00:00', 'Asia/Manila')));
    }
}
