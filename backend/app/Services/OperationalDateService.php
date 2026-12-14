<?php

namespace App\Services;

use App\Models\Shift;
use Carbon\Carbon;

class OperationalDateService
{
    /**
     * Determine the operational date for a given shift.
     *
     * Rule: The Night Shift belongs to the operational date on which it starts,
     * even when work continues into the next calendar day.
     */
    public function resolveForShift(?Shift $shift, ?Carbon $now = null): string
    {
        $tz = config('app.timezone', 'Africa/Cairo');
        $current = $now ? $now->copy()->setTimezone($tz) : Carbon::now($tz);

        if (! $shift || ! $shift->is_overnight) {
            return $current->toDateString();
        }

        $startMinutes = $this->timeToMinutes($shift->start_time);
        $endMinutes = $this->timeToMinutes($shift->end_time);
        $currentMinutes = ($current->hour * 60) + $current->minute;

        // If a shift spans across midnight (e.g. 22:00 -> 06:00) and we are currently
        // in the post-midnight portion before end_time, it belongs to yesterday's start date.
        if ($startMinutes > $endMinutes && $currentMinutes < $endMinutes) {
            return $current->copy()->subDay()->toDateString();
        }

        return $current->toDateString();
    }

    public function formatArabicDate(string $isoDate): string
    {
        return Carbon::parse($isoDate)->format('d/m/Y');
    }

    private function timeToMinutes(string $time): int
    {
        $parts = explode(':', $time);
        $hours = isset($parts[0]) ? (int) $parts[0] : 0;
        $minutes = isset($parts[1]) ? (int) $parts[1] : 0;

        return ($hours * 60) + $minutes;
    }
}
