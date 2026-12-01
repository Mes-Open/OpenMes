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
 * it is saved, so the existing ones are put right once, by when they were
 * entered.
 */
return new class extends Migration
{
    public function up(): void
    {
        $imports = DB::table('csv_imports')
            ->where('entity', 'work_orders')
            ->where('dry_run', false)
            // Only these can have changed the week of an order that was there.
            // One that was interrupted may not have counted what it changed.
            ->where('import_strategy', 'update_or_create')
            ->where(fn ($run) => $run->where('updated_rows', '>', 0)->orWhere('status', '!=', 'COMPLETED'))
            ->whereNotNull('options')
            ->orderBy('created_at')
            ->get(['tenant_id', 'options', 'created_at'])
            ->map(function ($import) {
                // What was chosen in the form is kept inside the run's own settings.
                $options = json_decode($import->options, true)['options'] ?? [];

                return [
                    'key' => $this->key($import->tenant_id, (int) ($options['import_week'] ?? 0), (int) ($options['production_year'] ?? 0)),
                    'at' => Carbon::parse($import->created_at),
                ];
            })
            ->groupBy('key')
            ->map(fn (Collection $runs) => $runs->pluck('at'));

        DB::table('work_orders')
            ->whereNotNull('week_number')
            ->whereNotNull('created_at')
            ->select('id', 'tenant_id', 'week_number', 'production_year', 'created_at', 'updated_at')
            ->chunkById(1000, function (Collection $orders) use ($imports) {
                foreach ($orders as $order) {
                    $year = $this->isoYear($order, $imports);
                    if ($year !== null && $year !== (int) $order->production_year) {
                        DB::table('work_orders')->where('id', $order->id)->update(['production_year' => $year]);
                    }
                }
            });
    }

    /** The years that were there are not kept, and the new ones are valid before too. */
    public function down(): void {}

    private function isoYear(object $order, Collection $imports): ?int
    {
        $week = (int) $order->week_number;
        $year = (int) $order->production_year;
        $created = Carbon::parse($order->created_at);
        $updated = Carbon::parse($order->updated_at ?? $order->created_at);

        // When the week may have been entered: with the order, or by a later
        // import that could have changed it.
        $entered = $imports->get($this->key($order->tenant_id, $week, $year), collect())
            ->filter(fn (Carbon $at) => $at->between($created, $updated))
            ->prepend($created);

        if ($year === 0) {
            return IsoWeek::nearestYear($week, $entered->last());
        }

        // The first days of January, while last year's week 52 or 53 is running.
        $lastYears = IsoWeek::exists($year - 1, $week) ? IsoWeek::monday($year - 1, $week) : null;
        if ($week >= 52 && $lastYears && $entered->contains(fn (Carbon $at) => $at->year === $year && $at->lt($lastYears->copy()->addWeek()))) {
            return $year - 1;
        }
        if (! IsoWeek::exists($year, $week)) {
            return $lastYears ? $year - 1 : null;
        }

        // Nobody plans a week more than half a year back: one that had passed
        // before the order was created is next year's, entered at the end of
        // this one. One that had not is simply overdue by now.
        $monday = IsoWeek::monday($year, $week);
        $passed = $created->gte($monday->copy()->addWeek());
        if ($passed && $monday->copy()->addWeeks(26)->lt($entered->last()) && IsoWeek::exists($year + 1, $week)) {
            return $year + 1;
        }

        return $year;
    }

    private function key(mixed $tenantId, int $week, int $year): string
    {
        return implode('/', [(int) $tenantId, $week, $year]);
    }
};
