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
     * The orders a run leaves material to that use any of the run's own
     * materials, each with a digest of what planning decides about it. Stock and
     * progress are not in it, so work going on does not make a draft stale.
     *
     * @param  list<int>  $runIds
     * @return array<int, string> work order id => digest
     */
    public function outsideDigests(array $runIds): array
    {
        $materials = fn (WorkOrder $order) => collect($order->process_snapshot['bom'] ?? [])
            ->map(fn (array $item) => $item['material_id'] ?? $item['material_code'] ?? null)->filter();
        $used = WorkOrder::whereKey($runIds)->get(['id', 'process_snapshot'])->flatMap($materials)->flip();
        $columns = $this->columns();
        $lineIds = $this->activeLineIds();

        return $this->outside($runIds)
            ->filter(fn (WorkOrder $order) => $materials($order)->contains(fn ($material) => $used->has($material)))
            ->mapWithKeys(fn (WorkOrder $order) => [$order->id => md5(json_encode([
                (float) $order->planned_qty,
                (int) $order->priority,
                $order->process_snapshot['bom'],
                $this->startsAt($order, $columns, $lineIds),
            ]))])
            ->all();
    }

    /**
     * Has an order joined the ones a run leaves material to, or changed in the
     * plan? One that has gone only leaves more for the run.
     *
     * @param  array<int, string>  $digests  from {@see outsideDigests()}, when the run was made
     * @param  list<int>  $runIds
     */
    public function outsideChanged(array $digests, array $runIds): bool
    {
        return array_diff_assoc($this->outsideDigests($runIds), $digests) !== [];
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
                'id', 'status', 'line_id', 'planned_qty', 'priority', 'priority_score', 'process_snapshot',
                'due_date', 'week_number', 'production_year', 'shift_number', 'planned_start_at', 'planned_end_at',
            ])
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
            $order->week_number !== null => ResourceCalendar::toMinutes($this->weekStart((int) $order->week_number, $order->production_year)),
            default => PHP_INT_MAX,
        };

        return $order->extraPlacements
            ->whereIn('line_id', $lineIds)
            ->map(fn (WorkOrderPlacement $placement) => $this->cellStart($placement->due_date->toDateString(), $placement->shift_number, $columns))
            ->push($primary)
            ->min();
    }

    /** @param  list<array{start: string, end: string, name: string}>  $columns */
    private function cellStart(string $date, ?int $shift, array $columns): int
    {
        return BoardCells::window($columns, $date, min(max(1, (int) $shift), count($columns)))[0];
    }

    /**
     * Without its year, a week number means the one nearest to today. Its year
     * is a calendar year, and around New Year the week can belong to the one
     * next to it: there too, the nearer one is meant.
     */
    private function weekStart(int $week, ?int $year): Carbon
    {
        $years = match (true) {
            ! $year => [now()->isoWeekYear - 1, now()->isoWeekYear, now()->isoWeekYear + 1],
            $week === 1 => [$year, $year + 1],
            $week >= 52 => [$year - 1, $year],
            default => [$year],
        };

        return collect($years)
            ->map(fn (int $isoYear) => now()->startOfDay()->setISODate($isoYear, $week))
            ->sortBy(fn (Carbon $monday) => abs($monday->diffInDays(now())))
            ->first();
    }
}
