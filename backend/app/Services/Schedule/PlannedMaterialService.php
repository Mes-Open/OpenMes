<?php

namespace App\Services\Schedule;

use App\Models\Line;
use App\Models\Shift;
use App\Models\WorkOrder;
use App\Models\WorkOrderPlacement;
use App\Services\Material\MaterialAllocationService;
use App\Services\Schedule\Finite\ResourceCalendar;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which planned orders stock covers, taken in the order they run.
 *
 * Every planned order counts, whatever week or line is on screen: an order on
 * Monday takes its material before one on Friday, also when only Friday is
 * shown. Orders in progress come first, then the rest by when they start. An
 * order that is short takes nothing: it cannot run, so it does not hold up the
 * orders behind it. One in progress runs anyway, so it keeps what there is.
 */
class PlannedMaterialService
{
    /** What an open order can be in. A paused order keeps its place in the plan. */
    private const OPEN_STATUSES = [
        ...WorkOrder::ACTIVE_STATUSES,
        WorkOrder::STATUS_PAUSED,
        WorkOrder::STATUS_CHANGE_HOLD,
    ];

    public function __construct(
        private readonly MaterialAllocationService $allocation,
    ) {}

    /**
     * Shortages of every planned order, and of each of the `$unplanned` ones.
     * An unplanned order is measured on its own against what the plan leaves:
     * could this one be added?
     *
     * @param  Collection<int, WorkOrder>  $unplanned
     * @return array<int, list<array<string, mixed>>> short lines keyed by work order id
     */
    public function shortages(Collection $unplanned): array
    {
        $planned = $this->plannedOrders();
        ['short' => $short, 'claimed' => $claimed] = $this->allocation->claimsOf($planned);

        return $short + $this->allocation->shortagesForWorkOrders(
            $unplanned->whereNotIn('id', $planned->modelKeys()),
            claimed: $claimed,
        );
    }

    /**
     * Stock all planned orders take together.
     *
     * @return array<int, float> material id => quantity
     */
    public function claims(): array
    {
        return $this->allocation->claimsOf($this->plannedOrders())['claimed'];
    }

    /**
     * Shortages of the orders an automatic scheduling run places, taken in the
     * given sequence after the orders it works around. Those in progress come
     * first here too, so no order that has not started, in the run or outside
     * it, takes material from one that has.
     *
     * @param  Collection<int, WorkOrder>  $run
     * @return array<int, list<array<string, mixed>>> short lines keyed by work order id
     */
    public function shortagesOfRun(Collection $run): array
    {
        $running = fn (WorkOrder $order) => $order->status === WorkOrder::STATUS_IN_PROGRESS;
        [$outsideRunning, $outsidePlanned] = $this->outside($run->pluck('id')->all())->partition($running);
        [$runRunning, $runWaiting] = $run->partition($running);

        $short = $this->allocation->shortagesForWorkOrders(
            collect([...$outsideRunning, ...$runRunning, ...$outsidePlanned, ...$runWaiting]),
            netted: true,
        );

        return array_intersect_key($short, $run->keyBy('id')->all());
    }

    /**
     * Orders an automatic scheduling run works around: those running or with a
     * planned start, other than the ones it schedules. To the scheduler a due
     * date alone is a deadline, not a place in the plan.
     *
     * @param  list<int>  $runIds
     * @return Collection<int, WorkOrder>
     */
    private function outside(array $runIds): Collection
    {
        return $this->plannedOrders()
            ->whereNotIn('id', $runIds)
            ->filter(fn (WorkOrder $order) => $order->status === WorkOrder::STATUS_IN_PROGRESS || $order->planned_start_at !== null)
            ->values();
    }

    /**
     * Open orders that are running or have a place on the board, in the order
     * they take material.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, WorkOrder>
     */
    private function plannedOrders(): \Illuminate\Database\Eloquent\Collection
    {
        $lineIds = $this->activeLineIds();
        $columns = $this->columns();

        return WorkOrder::query()
            ->with('extraPlacements')
            ->whereIn('status', self::OPEN_STATUSES)
            ->whereNotNull('process_snapshot')
            ->where(fn ($query) => $query
                ->where('status', WorkOrder::STATUS_IN_PROGRESS)
                ->orWhereHas('extraPlacements', fn ($placement) => $placement->whereIn('line_id', $lineIds))
                ->orWhere(fn ($placed) => $placed
                    ->whereIn('line_id', $lineIds)
                    ->where(fn ($date) => $date
                        ->whereNotNull('due_date')
                        ->orWhereNotNull('week_number')
                        ->orWhereNotNull('planned_start_at'))))
            ->get([
                'id', 'status', 'line_id', 'planned_qty', 'priority', 'priority_score',
                'due_date', 'week_number', 'production_year', 'shift_number', 'planned_start_at', 'planned_end_at',
                // Only the part that is read: with its routing, a snapshot is large.
                'process_snapshot->bom as snapshot_bom',
            ])
            ->each(fn (WorkOrder $order) => $order->setRawAttributes([
                ...array_diff_key($order->getAttributes(), ['snapshot_bom' => true]),
                'process_snapshot' => json_encode(['bom' => json_decode($order->getAttributes()['snapshot_bom'] ?? '[]', true)]),
            ], true))
            ->sortBy(fn (WorkOrder $order) => [
                $order->status === WorkOrder::STATUS_IN_PROGRESS ? 0 : 1,
                $this->startsAt($order, $columns, $lineIds),
                -(int) $order->priority,
                -(int) $order->priority_score,
                $order->id,
            ])
            ->values();
    }

    /** @return list<int> */
    private function activeLineIds(): array
    {
        return Line::where('is_active', true)->pluck('id')->all();
    }

    /**
     * The board's columns. With no shifts defined it splits the day evenly, by
     * a setting.
     *
     * @return list<array{start: string, end: string, name: string}>
     */
    private function columns(): array
    {
        $columns = BoardCells::columns(Shift::where('is_active', true)->get());
        if ($columns !== []) {
            return $columns;
        }

        $setting = DB::table('system_settings')->where('key', 'schedule_shifts_per_day')->value('value');
        $perDay = min(BoardCells::MAX_COLUMNS, max(1, (int) json_decode($setting ?? '1', true)));
        $at = fn (int $index) => sprintf('%02d:00', intdiv(24, $perDay) * $index % 24);

        return array_map(
            fn (int $index) => ['start' => $at($index), 'end' => $at($index + 1), 'name' => ''],
            range(0, $perDay - 1),
        );
    }

    /**
     * When the order's first segment starts, in epoch minutes, placed the way
     * the board draws it: on active lines only, and by its shift unless it has
     * a minute plan (dropping an order on a shift also fills in a planned
     * start, which stays behind when the shift is changed).
     *
     * @param  list<array{start: string, end: string, name: string}>  $columns
     * @param  list<int>  $lineIds
     */
    private function startsAt(WorkOrder $order, array $columns, array $lineIds): int
    {
        $date = $order->planned_start_at ?? $order->due_date;
        $primary = match (true) {
            ! in_array($order->line_id, $lineIds) => PHP_INT_MAX,
            $order->planned_start_at !== null && (! $order->shift_number || BoardCells::isExactPlan($order)) => ResourceCalendar::toMinutes($order->planned_start_at),
            $date !== null => $this->cellStart($date->toDateString(), $order->shift_number, $columns),
            $order->week_number !== null => ResourceCalendar::toMinutes($this->weekStart($order)),
            default => PHP_INT_MAX,
        };

        return $order->extraPlacements
            ->whereIn('line_id', $lineIds)
            ->map(fn (WorkOrderPlacement $placement) => $this->cellStart($placement->due_date->toDateString(), $placement->shift_number ?? $order->shift_number, $columns))
            ->push($primary)
            ->min();
    }

    /** @param  list<array{start: string, end: string, name: string}>  $columns */
    private function cellStart(string $date, ?int $shift, array $columns): int
    {
        return BoardCells::window($columns, $date, min(max(1, (int) $shift), count($columns)))[0];
    }

    /**
     * Without its year, a week number means the one nearest to today. The import
     * fills in the calendar year it is run in, so at New Year the week can
     * belong to the next or the previous one:
     *  - from November, week 1 is the coming one;
     *  - a year without a week 53 means the one before it, when that has one;
     *  - in January, last year's week 52 or 53 counts while it is still running.
     */
    private function weekStart(WorkOrder $order): Carbon
    {
        $week = (int) $order->week_number;
        $year = (int) $order->production_year;
        $monday = fn (int $isoYear) => now()->startOfDay()->setISODate($isoYear, $week);
        // 28 December is always in a year's last week.
        $hasWeek = fn (int $isoYear) => $week <= Carbon::create($isoYear, 12, 28)->isoWeek();

        return match (true) {
            $year === 0 => collect([-1, 0, 1])
                ->map(fn (int $offset) => $monday(now()->isoWeekYear + $offset))
                ->sortBy(fn (Carbon $start) => abs($start->diffInDays(now())))
                ->first(),
            $week === 1 && now()->greaterThanOrEqualTo(Carbon::create($year, 11)) => $monday($year + 1),
            ! $hasWeek($year) && $hasWeek($year - 1) => $monday($year - 1),
            $week >= 52 && $hasWeek($year - 1) && now()->year === $year && $monday($year - 1)->addWeek()->isFuture() => $monday($year - 1),
            default => $monday($year),
        };
    }
}
