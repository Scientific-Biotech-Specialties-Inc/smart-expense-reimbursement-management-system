<?php

namespace App\Modules\Shared\Services;

use Carbon\Carbon;

class BusinessDayCalculator
{
    public function isBusinessDay(Carbon $date): bool
    {
        $local = $date->copy()->setTimezone($this->timezone());

        if ($local->isWeekend()) {
            return false;
        }

        $holidays = config('serms_holidays.dates', []);

        return !in_array($local->format('Y-m-d'), $holidays, true);
    }

    public function addBusinessDays(Carbon $start, int $days): Carbon
    {
        $cursor = $start->copy()->setTimezone($this->timezone());
        $added = 0;

        while ($added < $days) {
            $cursor->addDay();
            if ($this->isBusinessDay($cursor)) {
                $added++;
            }
        }

        return $cursor->setTimezone($start->getTimezone());
    }

    public function countElapsedBusinessDays(Carbon $start, Carbon $end): int
    {
        if ($end->lte($start)) {
            return 0;
        }

        $tz = $this->timezone();
        $cursor = $start->copy()->setTimezone($tz)->startOfDay();
        $endDay = $end->copy()->setTimezone($tz)->startOfDay();
        $elapsed = 0;

        while ($cursor->lt($endDay)) {
            $cursor->addDay();
            if ($this->isBusinessDay($cursor)) {
                $elapsed++;
            }
        }

        return $elapsed;
    }

    public function remainingBusinessSeconds(Carbon $now, Carbon $dueAt): int
    {
        if ($now->gte($dueAt)) {
            return 0;
        }

        $tz = $this->timezone();
        $cursor = $now->copy()->setTimezone($tz);
        $end = $dueAt->copy()->setTimezone($tz);
        $seconds = 0;

        while ($cursor->lt($end)) {
            $nextDay = $cursor->copy()->addDay()->startOfDay();
            $sliceEnd = $nextDay->lt($end) ? $nextDay : $end->copy();

            if ($this->isBusinessDay($cursor)) {
                $seconds += (int) $cursor->diffInSeconds($sliceEnd);
            }

            $cursor = $sliceEnd;
        }

        return $seconds;
    }

    public function resumeDueDate(Carbon $now, int $remainingSeconds): Carbon
    {
        if ($remainingSeconds <= 0) {
            return $now->copy();
        }

        $cursor = $now->copy()->setTimezone($this->timezone());
        $left = $remainingSeconds;

        while ($left > 0) {
            $nextDay = $cursor->copy()->addDay()->startOfDay();
            $availableToday = (int) $cursor->diffInSeconds($nextDay);

            if ($this->isBusinessDay($cursor)) {
                if ($left <= $availableToday) {
                    return $cursor->copy()->addSeconds($left)->setTimezone($now->getTimezone());
                }
                $left -= $availableToday;
            }

            $cursor = $nextDay;
        }

        return $cursor->setTimezone($now->getTimezone());
    }

    private function timezone(): string
    {
        return (string) (config('serms_holidays.timezone') ?: 'Asia/Manila');
    }
}
