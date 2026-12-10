<?php

use App\Support\IsoWeek;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `production_year` becomes the ISO year an order's week belongs to, and is
 * read as it is saved from now on. Only rows that cannot be right are put
 * right. A saved week and year that exist stay as they are, even when the
 * import may have filled in the calendar year: whether a year was typed in or
 * filled in cannot be told from the row, and a typed one must not change.
 *
 * - A week 53 saved with a year that has none (an import on 1 January 2027
 *   filled in 2027 for week 53 of 2026) moves to the year next to it that has
 *   one. Two years with a week 53 are never only two years apart, so there is
 *   at most one.
 * - A missing year is filled in with the one in which the week is nearest to
 *   when the order was created, if that week was not over by then. Otherwise
 *   it stays empty and is read as the week nearest to today, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('work_orders')
            ->whereNotNull('week_number')
            ->whereNotNull('created_at')
            ->select('id', 'week_number', 'production_year', 'created_at')
            ->chunkById(1000, function (Collection $orders) {
                foreach ($orders as $order) {
                    $year = $this->isoYear((int) $order->week_number, (int) $order->production_year, Carbon::parse($order->created_at));
                    if ($year !== null && $year !== (int) $order->production_year) {
                        DB::table('work_orders')->where('id', $order->id)->update(['production_year' => $year]);
                    }
                }
            });
    }

    /** The rows changed held no week that exists, so there is nothing to go back to. */
    public function down(): void {}

    private function isoYear(int $week, int $year, Carbon $created): ?int
    {
        if ($year === 0) {
            $nearest = IsoWeek::nearestYear($week, $created);

            return $nearest !== null && IsoWeek::monday($nearest, $week)->addWeek()->gt($created) ? $nearest : null;
        }

        if (IsoWeek::exists($year, $week)) {
            return $year;
        }

        return collect([$year - 1, $year + 1])->first(fn (int $next) => IsoWeek::exists($next, $week));
    }
};
