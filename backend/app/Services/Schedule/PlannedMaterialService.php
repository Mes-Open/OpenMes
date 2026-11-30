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

/**
 * Which planned orders stock covers, taken in the order they run.
 *
 * Every planned order counts, whatever week or line is on screen: an order on
 * Monday takes its material before one on Friday, also when only Friday is
 * shown. Orders in progress come first, then the rest by when they start. As
 * in the automatic scheduler, an order that is short takes nothing: it cannot
 * run, so it does not hold up the orders behind it.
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
     * Stock taken by orders an automatic scheduling run works around: those
     * running or with a planned start, other than the ones it schedules. To the
     * scheduler a due date alone is a deadline, not a place in the plan.
     *
     * @param  list<int>  $runIds
     * @return array<int, float> material id => quantity
     */
    public function claimsOutside(array $runIds): array
    {
        return $this->allocation->claimsOf($this->plannedOrders()
            ->whereNotIn('id', $runIds)
            ->filter(fn (WorkOrder $order) => $order->status === WorkOrder::STATUS_IN_PROGRESS || $order->planned_start_at !== null)
        )['claimed'];
    }

    /**
     * Open orders that are running or have a place on the board, in the order
     * they take material.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, WorkOrder>
     */
    private function plannedOrders(): \Illuminate\Database\Eloquent\Collection
    {
        $lineIds = Line::where('is_active', true)->pluck('id');
        $columns = BoardCells::columns(Shift::where('is_active', true)->get());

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
                'due_date', 'week_number', 'shift_number', 'planned_start_at',
            ])
            ->sortBy(fn (WorkOrder $order) => [
                $order->status === WorkOrder::STATUS_IN_PROGRESS ? 0 : 1,
                $this->startsAt($order, $columns),
                -(int) $order->priority,
                -(int) $order->priority_score,
                $order->id,
            ])
            ->values();
    }

    /**
     * When the order's first segment starts, in epoch minutes, placed the way
     * the board draws it.
     *
     * @param  list<array{start: string, end: string, name: string}>  $columns
     */
    private function startsAt(WorkOrder $order, array $columns): int
    {
        $primary = match (true) {
            $order->planned_start_at !== null => ResourceCalendar::toMinutes($order->planned_start_at),
            $order->due_date !== null => $this->cellStart($order->due_date->toDateString(), $order->shift_number, $columns),
            $order->week_number !== null => ResourceCalendar::toMinutes($this->weekStart((int) $order->week_number)),
            default => PHP_INT_MAX,
        };

        return $order->extraPlacements
            ->map(fn (WorkOrderPlacement $placement) => $this->cellStart($placement->due_date->toDateString(), $placement->shift_number, $columns))
            ->push($primary)
            ->min();
    }

    /** @param  list<array{start: string, end: string, name: string}>  $columns */
    private function cellStart(string $date, ?int $shift, array $columns): int
    {
        $column = min(max(1, (int) $shift), max(1, count($columns)));

        return BoardCells::window($columns, $date, $column)[0]
            ?? ResourceCalendar::toMinutes(Carbon::parse($date)->startOfDay());
    }

    /** A week number carries no year, so it means the one nearest to today. */
    private function weekStart(int $week): Carbon
    {
        return collect([-1, 0, 1])
            ->map(fn (int $offset) => now()->startOfDay()->setISODate(now()->isoWeekYear + $offset, $week))
            ->sortBy(fn (Carbon $monday) => abs($monday->diffInDays(now())))
            ->first();
    }
}
