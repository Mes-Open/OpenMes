<?php

namespace App\Services\Dashboard;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\ProductionDowntime;
use App\Models\ProductType;
use App\Models\Shift;
use App\Models\WorkOrder;
use App\Models\WorkOrderOutputEntry;
use App\Models\Workstation;
use App\Services\Scrap\ScrapReportService;
use App\Support\ShiftWindow;
use App\Support\TimeSpans;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * "Production flow" — the dashboard widget that reads work in progress, yield,
 * throughput and downtime as one set (#343).
 *
 * Every row carries its `line_id`, so the dashboard's line filter narrows the
 * widget in the browser without another request; the query count does not
 * depend on the number of lines, shifts or orders.
 *
 * One definition per number, each reusing the maths of the screen it has to
 * agree with:
 *
 *  - WIP (now) — orders underway (WorkOrder::underway(), as the planner and
 *    the operator queue read it) and batches in progress, each batch at its
 *    stage: the step being worked on, or the step it waits for.
 *  - Yield — quality yield, (produced − scrap) ÷ produced: scrap entries over
 *    the output of completed batches in the window, the Scrap Reports maths
 *    ({@see ScrapReportService::ratePerLine()}), so yield + scrap rate = 100 %.
 *    It is neither plan attainment (produced ÷ planned) nor mass yield.
 *  - Throughput — output per plant shift from the output ledger, the source
 *    of "Output per hour", so the running shift's bar equals that chart's
 *    total. A shift belongs to the day it started, as in the shift monitor.
 *    Output recorded while no shift was scheduled is reported separately,
 *    never silently dropped.
 *  - Downtime — stops of the window, clipped to it, with the plant overview's
 *    rules: the total adds every stop station by station, the loss counts
 *    line time once and leaves planned stops out.
 */
class ProductionFlowService
{
    /** Length of the window, in days, today included. */
    public const DAYS = 30;

    public function __construct(private ScrapReportService $scrap) {}

    /**
     * @return array{from: string, to: string, wip: array<string, mixed>, yield: array<string, mixed>, throughput: array<string, mixed>, downtime: array<string, mixed>}
     */
    public function summary(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $from = $now->copy()->subDays(self::DAYS - 1)->startOfDay();
        // Active lines, as the line filter and the plant overview list them;
        // tenant-scoped, so rows of other plants never get in.
        $lineIds = Line::active()->pluck('id')->map(fn ($id) => (int) $id)->all();

        return [
            'from' => $from->toIso8601String(),
            'to' => $now->toIso8601String(),
            'wip' => $this->wip($lineIds),
            'yield' => $this->yield($lineIds, $from, $now),
            'throughput' => $this->throughput($lineIds, $from, $now),
            'downtime' => $this->downtime($lineIds, $from, $now),
        ];
    }

    /**
     * Orders underway per line and status, and in-progress batches per line
     * and stage.
     *
     * @param  array<int, int>  $lineIds
     * @return array{orders: array<int, array<string, mixed>>, stages: array<int, array<string, mixed>>}
     */
    private function wip(array $lineIds): array
    {
        if ($lineIds === []) {
            return ['orders' => [], 'stages' => []];
        }

        $orders = WorkOrder::underway()
            ->whereIn('line_id', $lineIds)
            ->groupBy('line_id', 'status')
            ->selectRaw('line_id, status, COUNT(*) as orders')
            ->toBase()
            ->get()
            ->map(fn ($row) => [
                'line_id' => (int) $row->line_id,
                'status' => $row->status,
                'orders' => (int) $row->orders,
            ])
            ->values()
            ->all();

        $open = [BatchStep::STATUS_IN_PROGRESS, BatchStep::STATUS_READY, BatchStep::STATUS_PENDING];
        $batches = Batch::query()
            ->where('status', Batch::STATUS_IN_PROGRESS)
            ->whereHas('workOrder', fn ($q) => $q->whereIn('line_id', $lineIds))
            ->with([
                'workOrder:id,line_id',
                'steps' => fn ($q) => $q->whereIn('status', $open)
                    ->orderBy('step_number')
                    ->select(['id', 'batch_id', 'step_number', 'name', 'status']),
            ])
            ->get(['id', 'work_order_id', 'target_qty']);

        $stages = [];
        foreach ($batches as $batch) {
            [$name, $waiting] = $this->stage($batch->steps);
            $key = $batch->workOrder->line_id.'|'.($waiting ? 'w' : 'a').'|'.$name;
            $stages[$key] ??= [
                'line_id' => (int) $batch->workOrder->line_id,
                'stage' => $name,
                'waiting' => $waiting,
                'batches' => 0,
                'units' => 0.0,
            ];
            $stages[$key]['batches']++;
            $stages[$key]['units'] += (float) $batch->target_qty;
        }

        return [
            'orders' => $orders,
            'stages' => array_values(array_map(fn (array $s) => [...$s, 'units' => round($s['units'], 2)], $stages)),
        ];
    }

    /**
     * Where a batch is: the first step being worked on, else the first step it
     * waits for (`waiting`), else null — no open step: every step done or
     * skipped (or none at all), the batch not closed yet.
     *
     * @param  Collection<int, BatchStep>  $openSteps  ordered by step number
     * @return array{0: ?string, 1: bool}
     */
    private function stage(Collection $openSteps): array
    {
        $active = $openSteps->firstWhere('status', BatchStep::STATUS_IN_PROGRESS);
        if ($active) {
            return [$active->name, false];
        }

        $next = $openSteps->first();

        return $next ? [$next->name, true] : [null, false];
    }

    /**
     * Scrap and produced quantity per line and product over the window.
     *
     * @param  array<int, int>  $lineIds
     * @return array{rows: array<int, array<string, mixed>>, products: array<int|string, string>}
     */
    private function yield(array $lineIds, Carbon $from, Carbon $to): array
    {
        $rows = collect($this->scrap->quantitiesPerLineAndProduct($from, $to))
            ->whereIn('line_id', $lineIds)
            ->values();

        $productIds = $rows->pluck('product_type_id')->filter()->unique()->values();
        $products = $productIds->isEmpty()
            ? collect()
            : ProductType::withTrashed()->whereIn('id', $productIds)->pluck('name', 'id');

        return [
            'rows' => $rows->all(),
            'products' => $products->all(),
        ];
    }

    /**
     * Output per plant shift that started in the window, per line.
     *
     * @param  array<int, int>  $lineIds
     * @return array{shifts: array<int, array<string, mixed>>, lines: array<int, array{line_id: int, per_shift: array<int, float>, outside_shifts: float}>}
     */
    private function throughput(array $lineIds, Carbon $from, Carbon $now): array
    {
        $plantShifts = Shift::runningOn(null);
        $windows = $this->shiftWindows($plantShifts, $from, $now);
        $shifts = array_map(fn (ShiftWindow $w) => [
            'start' => $w->start->toIso8601String(),
            'end' => $w->end->toIso8601String(),
            'date' => $w->businessDate,
            'name' => $w->shift?->code ?: $w->shift?->name,
            // Hours that have happened: the running shift counts to now.
            'hours' => round(max(0, $w->end->min($now)->getTimestamp() - $w->start->getTimestamp()) / 3600, 2),
            'current' => $w->contains($now),
        ], $windows);

        if ($lineIds === []) {
            return ['shifts' => $shifts, 'lines' => []];
        }

        // One aggregate query: a CASE column per shift, one for the time any
        // shift covers, and the window total. The bounds are bound Carbon
        // values — no user input reaches the SQL.
        $columns = ['line_id', 'COALESCE(SUM(delta), 0) AS total'];
        $bindings = [];
        foreach ($windows as $i => $w) {
            $columns[] = "COALESCE(SUM(CASE WHEN recorded_at >= ? AND recorded_at < ? THEN delta ELSE 0 END), 0) AS s{$i}";
            $bindings[] = $w->start;
            $bindings[] = $w->end;
        }
        // The time some shift covers: the window's shifts, plus the tail of a
        // shift that started the day before and runs into the window — that
        // output belongs to a shift, just not one of the bars.
        $covered = TimeSpans::merge([
            ...array_map(fn (ShiftWindow $w) => [$w->start->getTimestamp(), $w->end->getTimestamp()], $windows),
            ...array_map(fn (ShiftWindow $w) => [$from->getTimestamp(), $w->end->getTimestamp()], $this->tailsInto($plantShifts, $from)),
        ]);
        if ($covered !== []) {
            $conditions = [];
            foreach ($covered as [$start, $end]) {
                $conditions[] = '(recorded_at >= ? AND recorded_at < ?)';
                $bindings[] = Carbon::createFromTimestamp($start, $now->getTimezone());
                $bindings[] = Carbon::createFromTimestamp($end, $now->getTimezone());
            }
            $columns[] = 'COALESCE(SUM(CASE WHEN '.implode(' OR ', $conditions).' THEN delta ELSE 0 END), 0) AS in_shifts';
        }

        $rows = WorkOrderOutputEntry::query()
            ->whereIn('line_id', $lineIds)
            ->where('recorded_at', '>=', $from)
            ->where('recorded_at', '<=', $now)
            // A deleted order's output is gone from the order too.
            ->whereHas('workOrder')
            ->groupBy('line_id')
            ->selectRaw(implode(', ', $columns), $bindings)
            ->toBase()
            ->get();

        $lines = $rows->map(function ($row) use ($windows, $covered) {
            $perShift = [];
            foreach (array_keys($windows) as $i) {
                $perShift[] = round((float) $row->{"s{$i}"}, 2);
            }
            $inShifts = $covered === [] ? 0.0 : (float) $row->in_shifts;

            return [
                'line_id' => (int) $row->line_id,
                'per_shift' => $perShift,
                'outside_shifts' => round((float) $row->total - $inShifts, 2),
            ];
        })->values()->all();

        return ['shifts' => $shifts, 'lines' => $lines];
    }

    /**
     * Plant shift occurrences that started from $from up to now, oldest first.
     *
     * Plant-wide, as the plant overview reads the shift (ShiftWindow::current()
     * without a line): every scheduled occurrence of every active shift, each
     * over its whole span. Shifts of different coverage may overlap (a line's
     * own shift over a plant-wide one); each keeps its whole occurrence, as
     * "Output per hour" reads it, so the running shift's bar agrees with that
     * chart — output in the overlap counts in both bars, never in "outside
     * shifts". Without any shift configured, the fixed 06:00–18:00 /
     * 18:00–06:00 split.
     *
     * @param  Collection<int, Shift>  $shifts  Shift::runningOn(null)
     * @return array<int, ShiftWindow>
     */
    private function shiftWindows(Collection $shifts, Carbon $from, Carbon $now): array
    {
        $windows = [];

        for ($day = $from->copy()->startOfDay(); $day->lessThanOrEqualTo($now); $day->addDay()) {
            foreach ($this->occurrencesOn($shifts, $day) as $window) {
                if ($window->start->lessThan($now) && $window->start->greaterThanOrEqualTo($from)) {
                    $windows[] = $window;
                }
            }
        }

        // Stable: at the same start, runningOn()'s order stays.
        usort($windows, fn (ShiftWindow $a, ShiftWindow $b) => $a->start->getTimestamp() <=> $b->start->getTimestamp());

        return $windows;
    }

    /**
     * Shifts that started the day before $from and still run at $from — a
     * night shift's tail, the only part of the window before the first bar
     * that a shift covers.
     *
     * @param  Collection<int, Shift>  $shifts  Shift::runningOn(null)
     * @return array<int, ShiftWindow>
     */
    private function tailsInto(Collection $shifts, Carbon $from): array
    {
        return array_values(array_filter(
            $this->occurrencesOn($shifts, $from->copy()->subDay()->startOfDay()),
            fn (ShiftWindow $w) => $w->start->lessThan($from) && $w->end->greaterThan($from),
        ));
    }

    /**
     * The scheduled occurrences starting on a day, or the fixed split's two
     * when no shift is configured.
     *
     * @param  Collection<int, Shift>  $shifts
     * @return array<int, ShiftWindow>
     */
    private function occurrencesOn(Collection $shifts, Carbon $day): array
    {
        if ($shifts->isEmpty()) {
            return [
                ShiftWindow::fallbackAround($day->copy()->setTime(6, 0)),
                ShiftWindow::fallbackAround($day->copy()->setTime(18, 0)),
            ];
        }

        return $shifts->map(fn (Shift $shift) => ShiftWindow::startingOn($shift, $day->copy()))
            ->filter(fn (ShiftWindow $w) => $w->isScheduled())
            ->values()
            ->all();
    }

    /**
     * Stops of the window per line, plus minutes per line and reason.
     *
     * @param  array<int, int>  $lineIds
     * @return array{lines: array<int, array<string, mixed>>, reasons: array<int, array<string, mixed>>}
     */
    private function downtime(array $lineIds, Carbon $from, Carbon $now): array
    {
        if ($lineIds === []) {
            return ['lines' => [], 'reasons' => []];
        }

        // Inactive stations too, so a stop logged before one was retired still
        // finds its line.
        $stationLine = Workstation::whereIn('line_id', $lineIds)->pluck('line_id', 'id');
        $known = array_flip($lineIds);

        $stops = ProductionDowntime::with(['reason' => fn ($q) => $q->withTrashed()])
            ->where(fn ($q) => $q->whereIn('line_id', $lineIds)->orWhereIn('workstation_id', $stationLine->keys()))
            ->where('started_at', '<', $now)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from))
            ->get();

        $lines = [];
        $reasons = [];
        $plannedSpans = [];
        $lossSpans = [];

        foreach ($stops as $stop) {
            $lineId = ($stop->workstation_id ? $stationLine->get($stop->workstation_id) : null) ?? $stop->line_id;
            if (! isset($known[$lineId])) {
                continue;
            }

            $start = max($stop->started_at->getTimestamp(), $from->getTimestamp());
            $end = min(($stop->ended_at ?? $now)->getTimestamp(), $now->getTimestamp());
            if ($end <= $start) {
                continue;
            }

            $unclassified = $stop->needs_reason || $stop->reason === null;
            $kind = $unclassified ? 'unclassified' : ($stop->reason->kind?->value ?? 'unplanned');

            $lines[$lineId] ??= ['line_id' => (int) $lineId, 'seconds' => 0, 'stops' => 0, 'open' => 0];
            $lines[$lineId]['seconds'] += $end - $start;
            $lines[$lineId]['stops']++;
            $lines[$lineId]['open'] += $stop->ended_at === null ? 1 : 0;

            $reasonKey = $lineId.'|'.($unclassified ? '' : $stop->reason->id);
            $reasons[$reasonKey] ??= [
                'line_id' => (int) $lineId,
                'reason_id' => $unclassified ? null : $stop->reason->id,
                // Stored in English, translated on display (as the overview does).
                'name' => $unclassified ? __('Unclassified') : __($stop->reason->name),
                'kind' => $kind,
                'seconds' => 0,
            ];
            $reasons[$reasonKey]['seconds'] += $end - $start;

            if ($kind === 'planned') {
                $plannedSpans[$lineId][] = [$start, $end];
            } else {
                $lossSpans[$lineId][] = [$start, $end];
            }
        }

        $lineRows = [];
        foreach ($lines as $lineId => $line) {
            $planned = TimeSpans::merge($plannedSpans[$lineId] ?? []);
            $loss = TimeSpans::merge($lossSpans[$lineId] ?? []);
            $lossSeconds = TimeSpans::length($loss) - TimeSpans::overlap($loss, $planned);

            $lineRows[] = [
                'line_id' => $line['line_id'],
                'total_minutes' => (int) round($line['seconds'] / 60),
                'loss_minutes' => (int) round($lossSeconds / 60),
                'stops' => $line['stops'],
                'open' => $line['open'],
            ];
        }

        return [
            'lines' => $lineRows,
            'reasons' => array_values(array_map(fn (array $r) => [
                'line_id' => $r['line_id'],
                'reason_id' => $r['reason_id'],
                'name' => $r['name'],
                'kind' => $r['kind'],
                'minutes' => (int) round($r['seconds'] / 60),
            ], $reasons)),
        ];
    }
}
