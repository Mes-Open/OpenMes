<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * ISO 8601 weeks. A week belongs to the year its Thursday is in, so around New
 * Year that is not always the calendar year: 1 January 2027 is in week 53 of
 * 2026, and 29 December 2025 in week 1 of 2026.
 */
final class IsoWeek
{
    public static function monday(int $year, int $week): Carbon
    {
        return Carbon::today()->setISODate($year, $week);
    }

    /** Only some years have a week 53. */
    public static function exists(int $year, int $week): bool
    {
        // 28 December is always in a year's last week.
        return $week >= 1 && $week <= Carbon::create($year, 12, 28)->isoWeek();
    }

    /** @return list<int> the years that can be entered and have a week 53 */
    public static function yearsWithWeek53(): array
    {
        return array_values(array_filter(range(2000, 2100), fn (int $year) => self::exists($year, 53)));
    }

    /**
     * The year in which this week is closest to a date. Null when it is a
     * week 53 and none of the years around the date has one.
     */
    public static function nearestYear(int $week, CarbonInterface $date): ?int
    {
        return collect([-1, 0, 1])
            ->map(fn (int $offset) => $date->isoWeekYear + $offset)
            ->filter(fn (int $year) => self::exists($year, $week))
            ->sortBy(fn (int $year) => abs(self::monday($year, $week)->diffInDays($date)))
            ->first();
    }
}
