<?php

use App\Support\IsoWeek;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `production_year` becomes the ISO year an order's week belongs to. Until now
 * the import filled in the calendar year it was run in, so at New Year the week
 * could belong to the next or the previous one. From now on the year is read as
 * it is saved, so the existing ones are put right once.
 *
 * Only when the order was created is sure. A year that fits that stays, and a
 * missing one is filled in only when it does. The import history doesn't say which orders a run changed: going by it, a run of
 * other orders would move one that is overdue. The audit log has no imports
 * that ran in the queue, and undoing a move looks like a new week in it.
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

    /** The years that were there are not kept, and the new ones are valid before too. */
    public function down(): void {}

    private function isoYear(int $week, int $year, Carbon $created): ?int
    {
        if ($year === 0) {
            // A week that was over may have been set later. Without a year it
            // stays the one nearest to today.
            $nearest = IsoWeek::nearestYear($week, $created);

            return $nearest !== null && IsoWeek::monday($nearest, $week)->addWeek()->gt($created) ? $nearest : null;
        }

        // The first days of January, while last year's week 52 or 53 is running.
        $lastYears = IsoWeek::exists($year - 1, $week) ? IsoWeek::monday($year - 1, $week) : null;
        if ($week >= 52 && $lastYears && $created->year === $year && $created->lt($lastYears->copy()->addWeek())) {
            return $year - 1;
        }
        if (! IsoWeek::exists($year, $week)) {
            return $lastYears ? $year - 1 : null;
        }

        // Nobody plans a week more than half a year back, and it was entered
        // when the order was created or later: it is next year's, entered at
        // the end of this one.
        if (IsoWeek::monday($year, $week)->addWeeks(26)->lt($created) && IsoWeek::exists($year + 1, $week)) {
            return $year + 1;
        }

        return $year;
    }
};
