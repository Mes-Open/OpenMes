<?php

namespace App\Services\Schedule;

use App\Models\Line;
use App\Models\MaintenanceEvent;
use App\Models\MaintenanceSchedule;
use App\Models\ProcessTemplate;
use App\Models\ScheduleChangeLog;
use App\Models\Shift;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\WorkOrder\WorkOrderService;
use App\Support\IsoWeek;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The planner's shared brain: board assembly, placement writes, audit log and
 * undo. Both the Inertia web planner (Web\Admin\SchedulePlannerController) and
 * the mobile API (Api\V1\ScheduleController) call this, so the two surfaces
 * can't drift apart again — before this existed the API mirror silently lacked
 * extra-placement sync and audit logging, which made mobile edits invisible to
 * the Changes tab and impossible to undo.
 */
class SchedulePlannerService
{
    public const VIEW_MODES = ['weekly', 'daily', 'hourly', 'monthly'];

    public function __construct(
        private readonly PlannedMaterialService $plannedMaterial,
    ) {}

    /**
     * Everything the planner board renders for one view/range/line filter.
     *
     * @param  array{view_mode?:string|null, start_date?:string|null, line_id?:int|string|null}  $params
     */
    public function board(array $params = []): array
    {
        $settings = $this->loadSettings();

        $viewMode = trim($settings['schedule_view_mode'] ?? 'weekly', '"\'');
        // Fallback only — the board's shift columns follow the actual active
        // shifts (see below); this setting applies when none are defined.
        $shiftsPerDay = (int) trim($settings['schedule_shifts_per_day'] ?? '1', '"\'');
        $showWeekends = filter_var(trim($settings['schedule_show_weekends'] ?? 'true', '"\''), FILTER_VALIDATE_BOOLEAN);

        // Snap granularity for the hourly view (in minutes). Defaults to 15
        // and is constrained to a fixed list of UI-supported values.
        $slotMinutes = (int) trim($settings['schedule_slot_minutes'] ?? '15', '"\'');
        if (! in_array($slotMinutes, [5, 10, 15, 30, 60], true)) {
            $slotMinutes = 15;
        }

        if (! empty($params['view_mode']) && in_array($params['view_mode'], self::VIEW_MODES, true)) {
            $viewMode = $params['view_mode'];
        }

        // Calculate start date — anchor depends on view mode.
        // Weekly/monthly snap to start of week; daily/hourly anchor to the
        // specific day so navigating forward/back moves day-by-day.
        $rawStart = ! empty($params['start_date'])
            ? Carbon::parse($params['start_date'])
            : now();

        $startDate = match ($viewMode) {
            'hourly', 'daily' => $rawStart->copy()->startOfDay(),
            'monthly' => $rawStart->copy()->startOfMonth(),
            default => $rawStart->copy()->startOfWeek(),
        };

        [$rangeStart, $rangeEnd] = $this->calculateDateRange($viewMode, $startDate);

        $lineId = $params['line_id'] ?? null;

        // Every active line, loaded once: the board's line filter is a subset of
        // it, so filtering in PHP saves a second identical round trip (the
        // unfiltered board — the default — asked for the same rows twice).
        $allLines = Line::where('is_active', true)->orderBy('name')->get();
        $lines = empty($lineId)
            ? $allLines
            : $allLines->where('id', (int) $lineId)->values();
        $lineIds = $lines->pluck('id');

        // Load the distinct active shifts (e.g. Morning / Afternoon / Night).
        // Shifts are stored per line but share name/time, so collapse the
        // per-line duplicates by their actual time window — deduping by
        // sort_order would silently drop a column when two genuinely distinct
        // slots happen to share a sort_order.
        $shifts = Shift::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('start_time')
            ->get()
            ->unique(fn ($s) => $s->start_time.'|'.$s->end_time)
            ->values();

        // Draw a column per actual shift (clamped to the 4 the grid supports);
        // fall back to the schedule_shifts_per_day setting only when none exist.
        if ($shifts->isNotEmpty()) {
            $shiftsPerDay = min(4, max(1, $shifts->count()));
        }

        $workOrders = $this->boardOrders($lineIds, $rangeStart, $rangeEnd);

        $navPrev = match ($viewMode) {
            'daily', 'hourly' => $startDate->copy()->subDay(),
            'monthly' => $startDate->copy()->subMonth(),
            default => $startDate->copy()->subWeek(),
        };
        $navNext = match ($viewMode) {
            'daily', 'hourly' => $startDate->copy()->addDay(),
            'monthly' => $startDate->copy()->addMonth(),
            default => $startDate->copy()->addWeek(),
        };

        $maintenanceEvents = $this->maintenanceEventsInRange($rangeStart, $rangeEnd);

        // Backlog: unassigned work orders (no line or no due_date/week)
        $backlogOrders = WorkOrder::with(['productType', 'line', 'customer'])
            ->plannerBacklog()
            ->orderBy('priority_score', 'desc')
            ->orderBy('priority', 'desc')
            ->orderBy('due_date')
            ->get();

        // Component cover for everything on the board, in one pass, so a planner
        // can see an order is unbuildable before scheduling around it.
        $shortages = $this->plannedMaterial->shortages($backlogOrders);

        // High-value orders past due — powers the planner's overdue banner.
        $importantOverdue = WorkOrder::query()
            ->whereIn('status', WorkOrder::ACTIVE_STATUSES)
            ->whereNotNull('due_date')
            ->where('due_date', '<', now())
            ->whereHas('customer', fn ($q) => $q->whereIn('tier', ['gold', 'vip']));
        $importantOverdueCount = (clone $importantOverdue)->count();
        $importantOverdueOrders = $importantOverdue
            ->with('customer:id,name,tier')
            ->orderBy('due_date')
            ->limit(10)
            ->get()
            ->map(fn ($wo) => [
                'id' => $wo->id,
                'order_no' => $wo->order_no,
                'customer_name' => $wo->customer?->name,
                'tier' => $wo->customer?->tier?->value,
                'due_date' => $wo->due_date?->format('Y-m-d'),
            ])->all();

        $realtimeMode = trim($settings['realtime_mode'] ?? 'polling', '"\'');

        return [
            'workOrders' => $workOrders
                ->map(fn ($wo) => $this->flattenOrder($wo, $shortages[$wo->id] ?? []))
                ->values()
                ->all(),
            'lines' => $this->flattenLines($lines),
            'allLines' => $this->flattenLines($allLines),
            'shifts' => $shifts->map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'sort_order' => $s->sort_order,
                'start_time' => $s->start_time,
                'end_time' => $s->end_time,
            ])->values()->all(),
            'viewMode' => $viewMode,
            'shiftsPerDay' => $shiftsPerDay,
            'slotMinutes' => $slotMinutes,
            'showWeekends' => $showWeekends,
            'startDate' => $startDate->format('Y-m-d'),
            'rangeStart' => $rangeStart->format('Y-m-d'),
            'rangeEnd' => $rangeEnd->format('Y-m-d'),
            'navPrev' => $navPrev->format('Y-m-d'),
            'navNext' => $navNext->format('Y-m-d'),
            'backlogOrders' => $backlogOrders->map(fn ($wo) => [
                'id' => $wo->id,
                'order_no' => $wo->order_no,
                'product_name' => $wo->productType?->name,
                'customer_name' => $wo->customer?->name,
                'customer_tier' => $wo->customer?->tier?->value,
                'line_id' => $wo->line_id,
                'due_date' => $wo->due_date?->format('Y-m-d'),
                'planned_qty' => $wo->planned_qty,
                'status' => $wo->status,
                'priority' => $wo->priority,
                'priority_score' => $wo->priority_score,
                // Against what the planned orders leave.
                'has_material_shortage' => isset($shortages[$wo->id]),
                'material_shortages' => $shortages[$wo->id] ?? [],
            ])->values()->all(),
            'maintenanceEvents' => $maintenanceEvents->map(fn ($m) => [
                'id' => $m->id,
                'title' => $m->title,
                'event_type' => $m->event_type,
                'status' => $m->status,
                'line_id' => $m->line_id,
                'workstation_id' => $m->workstation_id,
                'schedule_id' => $m->schedule_id,
                'scheduled_at_date' => $m->scheduled_at?->format('Y-m-d'),
                'scheduled_at_time' => $m->scheduled_at?->format('H:i'),
                'scheduled_at_minute' => $m->scheduled_at
                    ? ($m->scheduled_at->hour * 60 + $m->scheduled_at->minute)
                    : null,
                'duration_minutes' => $m->scheduled_end_at
                    ? (int) $m->scheduled_at->diffInMinutes($m->scheduled_end_at)
                    : 60,
                'description' => $m->description,
            ])->values()->all(),
            // Defined maintenance (schedules) offered in the planner's "Add
            // maintenance" modal — drop one onto a line/day as a yellow tile.
            'maintenanceSchedules' => MaintenanceSchedule::where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'event_type', 'line_id', 'workstation_id', 'description'])
                ->map(fn ($s) => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'event_type' => $s->event_type,
                    'line_id' => $s->line_id,
                    'workstation_id' => $s->workstation_id,
                    'description' => $s->description,
                ])->values()->all(),
            'realtimeMode' => $realtimeMode,
            'overdueImportant' => [
                'count' => $importantOverdueCount,
                'orders' => $importantOverdueOrders,
            ],
        ];
    }

    /**
     * The active orders the board draws for these lines and range: every
     * order placed on one of the lines (primary or extra segment) whose
     * placement, minute plan or due date falls in the range. Also what the
     * planner's staffing cells count, so a badge never disagrees with the
     * blocks under it.
     *
     * @param  iterable<int>  $lineIds
     * @return \Illuminate\Database\Eloquent\Collection<int, WorkOrder>
     */
    public function boardOrders(iterable $lineIds, Carbon $rangeStart, Carbon $rangeEnd): \Illuminate\Database\Eloquent\Collection
    {
        $lineIds = collect($lineIds)->values();

        return WorkOrder::with(['productType', 'line', 'customer', 'extraPlacements'])
            ->whereIn('status', WorkOrder::ACTIVE_STATUSES)
            ->where(function ($q) use ($lineIds) {
                // An order shows on every line it runs on — its primary
                // placement or any extra segment.
                $q->whereIn('line_id', $lineIds)
                    ->orWhereHas('extraPlacements', fn ($q2) => $q2->whereIn('line_id', $lineIds));
            })
            ->where(function ($q) use ($rangeStart, $rangeEnd) {
                $q->whereBetween('due_date', [$rangeStart, $rangeEnd])
                    ->orWhereBetween('planned_start_at', [$rangeStart, $rangeEnd])
                    ->orWhere(fn ($span) => $span->where('planned_start_at', '<=', $rangeEnd)->where('end_date', '>=', $rangeStart->copy()->subDay()))
                    // Extra segments are scheduled independently — an order
                    // with any segment in the range must ship too.
                    ->orWhereHas('extraPlacements', fn ($q2) => $q2->whereBetween('due_date', [$rangeStart, $rangeEnd])
                        ->orWhere(fn ($span) => $span->where('due_date', '<=', $rangeEnd)->where('end_date', '>=', $rangeStart->copy()->subDay())))
                    ->orWhere(fn ($span) => $span->whereNull('planned_start_at')->where('due_date', '<=', $rangeEnd)->where('end_date', '>=', $rangeStart->copy()->subDay()))
                    ->orWhere(function ($q2) use ($rangeStart, $rangeEnd) {
                        // Minute-planned orders that overlap the visible range
                        $q2->whereNotNull('planned_start_at')
                            ->whereNotNull('planned_end_at')
                            ->where('planned_start_at', '<', $rangeEnd)
                            ->where('planned_end_at', '>', $rangeStart);
                    })
                    // Match by week if due_date is null
                    ->orWhere(fn ($q2) => $q2->whereNull('due_date')->plannedForWeeks($rangeStart, $rangeEnd));
            })
            ->orderBy('priority', 'desc')
            ->orderBy('due_date')
            ->get();
    }

    /**
     * Move / re-place an order. Only fields present in `$input` are touched, so
     * a partial edit (a single-segment drag, the capacity drill-down, a stale
     * client) can't silently null or revert placements it didn't mean to change.
     *
     * @return array{conflict:bool, message?:string, warnings?:array<string>}
     */
    /**
     * Place a maintenance event on the planner (the "Add maintenance" modal). A
     * defined schedule (schedule_id) pre-fills the title / type / line; a bare
     * title + event_type works too. Lands as a pending tile at the chosen slot.
     *
     * @param  array<string, mixed>  $input
     */
    public function createMaintenanceEvent(array $input): MaintenanceEvent
    {
        $schedule = ! empty($input['schedule_id'])
            ? MaintenanceSchedule::find($input['schedule_id'])
            : null;

        $scheduledAt = Carbon::parse($input['scheduled_at']);
        $duration = (int) ($input['duration_minutes'] ?? 60);

        return MaintenanceEvent::create([
            'title' => $input['title'] ?? $schedule?->name ?? 'Maintenance',
            'event_type' => $input['event_type'] ?? $schedule?->event_type ?? MaintenanceEvent::TYPE_PLANNED,
            'status' => MaintenanceEvent::STATUS_PENDING,
            'line_id' => $input['line_id'] ?? $schedule?->line_id,
            'workstation_id' => $input['workstation_id'] ?? $schedule?->workstation_id,
            'schedule_id' => $schedule?->id,
            'scheduled_at' => $scheduledAt,
            'scheduled_end_at' => $scheduledAt->copy()->addMinutes(max(1, $duration)),
            'description' => $input['description'] ?? $schedule?->description,
        ]);
    }

    public function updateOrder(WorkOrder $workOrder, array $input, bool $force = false): array
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($workOrder, $input, $force) {
            $workOrder->setRawAttributes(WorkOrder::whereKey($workOrder->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);

            return $this->updateOrderLocked($workOrder, $input, $force);
        });
    }

    private function updateOrderLocked(WorkOrder $workOrder, array $input, bool $force): array
    {
        $data = [];
        foreach (['line_id', 'due_date', 'week_number', 'shift_number', 'end_date', 'end_shift_number'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = $input[$field] ?: null;
            }
        }

        if (array_key_exists('week_number', $data) || ! empty($input['production_year'])) {
            $week = array_key_exists('week_number', $data) ? $data['week_number'] : $workOrder->week_number;
            $year = (int) ($input['production_year'] ?? 0);
            // Sent with a due date in that week, it is the week of that date.
            $due = ! empty($data['due_date']) ? Carbon::parse($data['due_date']) : null;
            if (! $year && $due?->isoWeek() === (int) $week) {
                $year = $due->isoWeekYear;
            }
            $data['production_year'] = $this->yearOfWeek($workOrder, (int) $week, $year);
        }

        $newPrimary = array_key_exists('line_id', $data) ? $data['line_id'] : $workOrder->line_id;

        $snapshotBefore = $this->placementSnapshot($workOrder);

        // Minute-level planning timestamps. Only touch the columns if the
        // caller explicitly carried them so we don't accidentally wipe them
        // out from shift-level edits.
        foreach (['planned_start_at', 'planned_end_at'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = $input[$field] ?: null;
            }
        }

        $start = array_key_exists('planned_start_at', $data) ? $data['planned_start_at'] : $workOrder->planned_start_at;
        $end = array_key_exists('planned_end_at', $data) ? $data['planned_end_at'] : $workOrder->planned_end_at;
        if ($start && $end && Carbon::parse($end)->lte(Carbon::parse($start))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['planned_end_at' => __('Planned end must be after planned start.')]);
        }

        // Conflict detection: if the resulting interval has both endpoints and a line is
        // assigned, refuse the update when it would run more active WOs on the line
        // at once than its max_parallel_orders — unless the caller explicitly forces.
        // The minute plan lives on the primary placement only; extra segments
        // are coarse (day + shift) and never carry a minute window. A forced
        // save skips the check, and with it the line lock: applying a whole
        // simulation forces every order in one transaction, and holding each
        // line there would deadlock against a planner dragging on the board.
        if (! $force && $start && $end && $newPrimary !== null) {
            if ($this->minuteConflictExists($workOrder, [(int) $newPrimary], $start, $end)) {
                return [
                    'conflict' => true,
                    'message' => $this->conflictMessage((int) $newPrimary),
                ];
            }
        }

        $endDate = array_key_exists('end_date', $data) ? $data['end_date'] : $workOrder->end_date;
        if ($start && $endDate && Carbon::parse($endDate)->startOfDay()->lt(Carbon::parse($start)->startOfDay())) {
            throw \Illuminate\Validation\ValidationException::withMessages(['end_date' => __('End date cannot precede planned start.')]);
        }

        $workOrder->update($data);

        // Sync the extra segments when the caller carries them: update rows by
        // id, create rows without one, delete rows the client dropped. Losing
        // the primary line (unassign) always clears every segment.
        if ($newPrimary === null) {
            $workOrder->extraPlacements()->delete();
        } elseif (array_key_exists('extra_placements', $input)) {
            $incoming = collect($input['extra_placements'] ?? []);
            $keepIds = $incoming->pluck('id')->filter()->map(fn ($id) => (int) $id);
            $workOrder->extraPlacements()->whereNotIn('id', $keepIds)->delete();
            foreach ($incoming as $row) {
                $attrs = [
                    'line_id' => $row['line_id'],
                    'due_date' => $row['due_date'],
                    'shift_number' => $row['shift_number'] ?? null,
                    'end_date' => $row['end_date'] ?? null,
                    'end_shift_number' => $row['end_shift_number'] ?? null,
                ];
                $existing = ! empty($row['id']) ? $workOrder->extraPlacements()->find($row['id']) : null;
                $existing ? $existing->update($attrs) : $workOrder->extraPlacements()->create($attrs);
            }
        }

        $change = $this->logChange($workOrder, $snapshotBefore);
        app(\App\Services\Schedule\Insights\StaffingSnapshots::class)->capture($workOrder);

        // Batch preparation may write the snapshot the cross-line check reads.
        $batchWarnings = $this->prepareBatchAndWarn($workOrder);
        $crossLine = $this->crossLineWarnings($workOrder);

        return [
            'conflict' => false,
            'warnings' => [...$batchWarnings, ...$crossLine],
            // The subset above about steps on other lines' workstations, so a
            // caller placing many orders at once can summarise them.
            'cross_line_warnings' => $crossLine,
            // The change-log row this edit wrote; null when nothing changed.
            'change_log_id' => $change?->id,
        ];
    }

    /**
     * Minute-level move/resize (both timestamps), or the legacy shift-level
     * span edit when they're absent.
     *
     * @return array{conflict:bool, message?:string}
     */
    public function resizeOrder(WorkOrder $workOrder, array $input, bool $force = false): array
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($workOrder, $input, $force) {
            $workOrder->setRawAttributes(WorkOrder::whereKey($workOrder->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);

            return $this->resizeOrderLocked($workOrder, $input, $force);
        });
    }

    private function resizeOrderLocked(WorkOrder $workOrder, array $input, bool $force): array
    {
        $snapshotBefore = $this->placementSnapshot($workOrder);

        if (! empty($input['planned_start_at']) && ! empty($input['planned_end_at'])) {
            // Minute windows live on the primary placement only.
            // A forced resize skips the check and its line lock, as in updateOrderLocked().
            if ($workOrder->line_id && ! $force) {
                if ($this->minuteConflictExists(
                    $workOrder,
                    [$workOrder->line_id],
                    $input['planned_start_at'],
                    $input['planned_end_at'],
                )) {
                    return [
                        'conflict' => true,
                        'message' => $this->conflictMessage((int) $workOrder->line_id),
                    ];
                }
            }

            $workOrder->update([
                'planned_start_at' => $input['planned_start_at'],
                'planned_end_at' => $input['planned_end_at'],
            ]);
            $this->logChange($workOrder, $snapshotBefore);
            app(\App\Services\Schedule\Insights\StaffingSnapshots::class)->capture($workOrder);

            return ['conflict' => false];
        }

        // Allow null to clear span (legacy shift-level behaviour)
        if (($input['end_date'] ?? null) === null && ($input['end_shift_number'] ?? null) === null) {
            $workOrder->update(['end_date' => null, 'end_shift_number' => null]);
        } else {
            $workOrder->update([
                'end_date' => $input['end_date'],
                'end_shift_number' => $input['end_shift_number'],
            ]);
        }
        $this->logChange($workOrder, $snapshotBefore);
        app(\App\Services\Schedule\Insights\StaffingSnapshots::class)->capture($workOrder);

        return ['conflict' => false];
    }

    /** The last planner edits, newest first — the backlog rail's Changes tab. */
    public function recentChanges(int $limit = 50): array
    {
        return ScheduleChangeLog::with(['workOrder:id,order_no', 'user:id,name'])
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'work_order_id' => $c->work_order_id,
                'order_no' => $c->workOrder?->order_no,
                'action' => $c->action,
                'before' => $c->before,
                'after' => $c->after,
                'user' => $c->user?->name,
                'undone_at' => $c->undone_at?->toIso8601String(),
                'created_at' => $c->created_at->toIso8601String(),
            ])->values()->all();
    }

    /**
     * Revert one edit: restore the order's placement snapshot from before it.
     * The revert is itself logged (action 'undo'), so it can be undone too.
     */
    public function undoChange(ScheduleChangeLog $change): bool
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($change) {
            $order = WorkOrder::whereKey($change->work_order_id)->lockForUpdate()->first();
            $change->setRelation('workOrder', $order);

            return $this->undoChangeLocked($change);
        });
    }

    private function undoChangeLocked(ScheduleChangeLog $change): bool
    {
        $workOrder = $change->workOrder;
        if (! $workOrder) {
            return false;
        }

        $current = $this->placementSnapshot($workOrder);
        $s = $change->before ?? [];

        $workOrder->update([
            'line_id' => $s['line_id'] ?? null,
            'due_date' => $s['due_date'] ?? null,
            'week_number' => $s['week_number'] ?? null,
            'production_year' => array_key_exists('production_year', $s)
                ? $s['production_year']
                : $this->yearNotLogged($change, $workOrder, (int) ($s['week_number'] ?? 0)),
            'shift_number' => $s['shift_number'] ?? null,
            'end_date' => $s['end_date'] ?? null,
            'end_shift_number' => $s['end_shift_number'] ?? null,
            'planned_start_at' => $s['planned_start_at'] ?? null,
            'planned_end_at' => $s['planned_end_at'] ?? null,
        ]);
        $workOrder->extraPlacements()->delete();
        foreach ($s['placements'] ?? [] as $p) {
            $workOrder->extraPlacements()->create($p);
        }

        $change->update(['undone_at' => now()]);
        ScheduleChangeLog::create([
            'work_order_id' => $workOrder->id,
            'user_id' => auth()->id(),
            'action' => 'undo',
            'before' => $current,
            'after' => $this->placementSnapshot($workOrder->fresh('extraPlacements')),
        ]);
        app(\App\Services\Schedule\Insights\StaffingSnapshots::class)->capture($workOrder);

        return true;
    }

    /**
     * The year to save when the order's week is set: the one given with it, or
     * its own while the week stays the same, or else the one in which the new
     * week is closest to the old one, or to today when the old one has passed.
     *
     * @param  int  $week  0 when the order is no longer planned for a week
     * @param  int  $year  0 when none was given
     */
    private function yearOfWeek(WorkOrder $workOrder, int $week, int $year): ?int
    {
        if ($week === 0 || ($year === 0 && $week === (int) $workOrder->week_number)) {
            return $workOrder->production_year;
        }

        $saved = $year ?: IsoWeek::nearestYear($week, max($workOrder->weekStart(), Carbon::today()));
        if ($saved === null || ! IsoWeek::exists($saved, $week)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['week_number' => $saved === null
                ? __('There is no week :week around today. Enter its year.', ['week' => $week])
                : __('There is no week :week in :year.', ['week' => $week, 'year' => $saved])]);
        }

        return $saved;
    }

    /**
     * The year of a week restored from a change logged before the year was. At
     * that time edits left the year alone, so while the order has no week, its
     * year is still the one of the week it had. Unless that was long over when
     * the change was made: then it is a calendar year from an import at New
     * Year. The migration that corrects those leaves out orders without a week.
     */
    private function yearNotLogged(ScheduleChangeLog $change, WorkOrder $workOrder, int $week): ?int
    {
        $year = $workOrder->production_year;
        $kept = ! $workOrder->week_number && $year && IsoWeek::exists($year, $week)
            && IsoWeek::monday($year, $week)->addWeeks(26)->gte($change->created_at);

        return match (true) {
            $kept, $week === 0, $week === (int) $workOrder->week_number => $year,
            default => IsoWeek::nearestYear($week, max($workOrder->weekStart(), $change->created_at)) ?? $year,
        };
    }

    /**
     * Everything the planner can change about an order's schedule, as one
     * comparable/restorable array.
     */
    public function placementSnapshot(WorkOrder $workOrder): array
    {
        return [
            'line_id' => $workOrder->line_id,
            'due_date' => $workOrder->due_date?->format('Y-m-d'),
            'week_number' => $workOrder->week_number,
            'production_year' => $workOrder->production_year,
            'shift_number' => $workOrder->shift_number,
            'end_date' => $workOrder->end_date?->format('Y-m-d'),
            'end_shift_number' => $workOrder->end_shift_number,
            'planned_start_at' => $workOrder->planned_start_at?->toIso8601String(),
            'planned_end_at' => $workOrder->planned_end_at?->toIso8601String(),
            'placements' => $workOrder->loadMissing('extraPlacements')->extraPlacements->map(fn ($p) => [
                'line_id' => $p->line_id,
                'due_date' => $p->due_date->format('Y-m-d'),
                'shift_number' => $p->shift_number,
                'end_date' => $p->end_date?->format('Y-m-d'),
                'end_shift_number' => $p->end_shift_number,
            ])->values()->all(),
        ];
    }

    /** Log the edit when the snapshot actually changed; the row written, or null. */
    public function logChange(WorkOrder $workOrder, array $before): ?ScheduleChangeLog
    {
        $after = $this->placementSnapshot($workOrder->fresh('extraPlacements'));
        if ($before == $after) {
            return null;
        }

        return ScheduleChangeLog::create([
            'work_order_id' => $workOrder->id,
            'user_id' => auth()->id(),
            'action' => 'reschedule',
            'before' => $before,
            'after' => $after,
        ]);
    }

    /**
     * Would the proposed window put more orders on one of the given lines at
     * the same moment than the line can run in parallel? A line's capacity is
     * its `max_parallel_orders` (1 = any overlap is a conflict). Minute windows
     * always live on an order's primary line — extra segments are coarse and
     * never conflict here.
     */
    public function minuteConflictExists(WorkOrder $workOrder, array $lineIds, string $startAt, string $endAt): bool
    {
        // Lock the target lines before reading what runs on them: two planners
        // dropping orders into the same window would otherwise both read the
        // same orders, both see room and both save. The second one now waits
        // here and then reads the first one's order.
        // NO KEY UPDATE on Postgres: it serialises these checks just the same but
        // does not block foreign-key checks (a placement or order row pointing at
        // the line), which a plain FOR UPDATE would, inviting deadlocks.
        $lines = Line::whereIn('id', $lineIds);
        $lines = DB::connection()->getDriverName() === 'pgsql' ? $lines->lock('for no key update') : $lines->lockForUpdate();
        $capacities = $lines->get(['id', 'max_parallel_orders'])->keyBy('id');

        $others = WorkOrder::query()
            ->whereIn('line_id', $lineIds)
            ->where('id', '!=', $workOrder->id)
            ->whereIn('status', WorkOrder::ACTIVE_STATUSES)
            ->whereNotNull('planned_start_at')
            ->whereNotNull('planned_end_at')
            ->where('planned_start_at', '<', $endAt)
            ->where('planned_end_at', '>', $startAt)
            ->get(['id', 'line_id', 'planned_start_at', 'planned_end_at'])
            ->groupBy('line_id');

        if ($others->isEmpty()) {
            return false;
        }

        foreach ($others as $lineId => $orders) {
            $capacity = $capacities->get($lineId)?->parallelOrderCapacity() ?? 1;
            if ($this->peakConcurrency($orders, $startAt, $endAt) >= $capacity) {
                return true;
            }
        }

        return false;
    }

    /** The conflict message for a line, naming its capacity when it runs more than one order. */
    private function conflictMessage(int $lineId): string
    {
        $capacity = Line::find($lineId)?->parallelOrderCapacity() ?? 1;

        return $capacity > 1
            ? __('This time slot would put more than :count work orders on this line at the same time.', ['count' => $capacity])
            : __('This time slot overlaps another work order on the same line.');
    }

    /**
     * The most of the given orders running at any one moment inside the
     * window. Ends are exclusive: an order finishing at 10:00 and another
     * starting at 10:00 never run together.
     *
     * Compared as wall-clock strings, the way the query above and the stored
     * columns treat them, so an offset on the input cannot shift the window.
     *
     * @param  \Illuminate\Support\Collection<int, WorkOrder>  $orders
     */
    private function peakConcurrency(\Illuminate\Support\Collection $orders, string $startAt, string $endAt): int
    {
        $wall = fn ($value) => Carbon::parse($value)->format('Y-m-d H:i:s');
        $start = $wall($startAt);
        $end = $wall($endAt);

        $events = [];
        foreach ($orders as $order) {
            $events[] = [max($order->planned_start_at->format('Y-m-d H:i:s'), $start), 1];
            $events[] = [min($order->planned_end_at->format('Y-m-d H:i:s'), $end), -1];
        }
        // At the same instant an end is processed before a start.
        usort($events, fn ($a, $b) => strcmp($a[0], $b[0]) ?: $a[1] <=> $b[1]);

        $running = 0;
        $peak = 0;
        foreach ($events as [, $delta]) {
            $running += $delta;
            $peak = max($peak, $running);
        }

        return $peak;
    }

    /**
     * @param  list<array<string, mixed>>  $shortages  short component lines for this
     *                                                 order, empty when stock covers it
     */
    public function flattenOrder(WorkOrder $wo, array $shortages = []): array
    {
        $planned = (float) $wo->planned_qty;
        $produced = (float) $wo->produced_qty;

        return [
            // Cannot be built from the stock earlier orders leave. Carries the
            // offending lines so the tile can say what is missing without another call.
            'has_material_shortage' => $shortages !== [],
            'material_shortages' => $shortages,
            'id' => $wo->id,
            'order_no' => $wo->order_no,
            'customer_name' => $wo->customer?->name,
            'customer_tier' => $wo->customer?->tier?->value,
            'priority_score' => $wo->priority_score,
            'product_name' => $wo->productType?->name,
            'line_id' => $wo->line_id,
            'secondary_line_id' => $wo->secondary_line_id,
            'product_type_id' => $wo->product_type_id,
            'status' => $wo->status,
            'priority' => $wo->priority,
            'planned_qty' => $wo->planned_qty,
            'produced_qty' => $wo->produced_qty,
            'progress_percent' => $planned > 0 ? (int) round($produced / $planned * 100) : 0,
            'is_overdue' => $wo->due_date
                && $wo->due_date->lt(today())
                && ! in_array($wo->status, WorkOrder::TERMINAL_STATUSES),
            'due_date' => $wo->due_date?->format('Y-m-d'),
            'end_date' => $wo->end_date?->format('Y-m-d'),
            'placements' => $wo->extraPlacements->map(fn ($p) => [
                'id' => $p->id,
                'line_id' => $p->line_id,
                'due_date' => $p->due_date->format('Y-m-d'),
                'shift_number' => $p->shift_number,
                'end_date' => $p->end_date?->format('Y-m-d'),
                'end_shift_number' => $p->end_shift_number,
            ])->values()->all(),
            'week_number' => $wo->week_number,
            'week_start' => $wo->weekStart()?->format('Y-m-d'),
            'month_number' => $wo->month_number,
            'shift_number' => $wo->shift_number,
            'end_shift_number' => $wo->end_shift_number,
            'planned_start_at' => $wo->planned_start_at?->toIso8601String(),
            'planned_end_at' => $wo->planned_end_at?->toIso8601String(),
        ];
    }

    /**
     * The schedule placement is persisted before this runs. These side-effects
     * can throw on incomplete product data (missing BOM material, lot
     * allocation, …); that must NOT 500 the schedule drag and discard the
     * user's placement — collect it as a warning instead so the edit succeeds.
     *
     * @return array<string>
     */
    private function prepareBatchAndWarn(WorkOrder $workOrder): array
    {
        $warnings = [];

        try {
            // If line assigned and no process_snapshot yet — generate it from product type
            if ($workOrder->line_id && $workOrder->product_type_id && empty($workOrder->process_snapshot)) {
                $processTemplate = ProcessTemplate::where('product_type_id', $workOrder->product_type_id)
                    ->where('is_active', true)
                    ->orderBy('version', 'desc')
                    ->first();
                if ($processTemplate) {
                    $workOrder->update(['process_snapshot' => $processTemplate->toSnapshot()]);
                }
            }

            // Auto-create first batch if none exist and WO has line + snapshot
            if ($workOrder->line_id && ! empty($workOrder->process_snapshot) && $workOrder->batches()->count() === 0) {
                app(WorkOrderService::class)->createBatch($workOrder, $workOrder->planned_qty);
            }
        } catch (\Throwable $e) {
            report($e);
            $warnings[] = __('Scheduled, but the batch could not be prepared automatically: :msg', ['msg' => $e->getMessage()]);
        }

        return $warnings;
    }

    /**
     * One warning per routing step whose workstation belongs to another line
     * than the order's.
     *
     * @return array<string>
     */
    private function crossLineWarnings(WorkOrder $workOrder): array
    {
        $warnings = [];

        if ($workOrder->line_id && ! empty($workOrder->process_snapshot)) {
            $lineWorkstationIds = Workstation::where('line_id', $workOrder->line_id)->pluck('id')->toArray();
            foreach ($workOrder->process_snapshot['steps'] ?? [] as $step) {
                if (! empty($step['workstation_id']) && ! in_array($step['workstation_id'], $lineWorkstationIds)) {
                    $warnings[] = __('Step ":step" uses workstation ":ws" from another line.', [
                        'step' => $step['name'],
                        'ws' => $step['workstation_name'] ?? $step['workstation_id'],
                    ]);
                }
            }
        }

        return $warnings;
    }

    /**
     * Real maintenance events in range, plus virtual occurrences projected from
     * active recurring schedules (the board draws the whole visible range, not
     * just each schedule's next_due_at).
     */
    private function maintenanceEventsInRange(Carbon $rangeStart, Carbon $rangeEnd)
    {
        $maintenanceEvents = MaintenanceEvent::with(['line', 'workstation'])
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '>=', $rangeStart)
            ->where('scheduled_at', '<=', $rangeEnd)
            ->orderBy('scheduled_at')
            ->get();

        $activeSchedules = MaintenanceSchedule::with(['line', 'workstation'])
            ->where('is_active', true)
            ->whereNotNull('next_due_at')
            ->get();

        foreach ($activeSchedules as $schedule) {
            $intervalDays = match ($schedule->frequency) {
                'daily' => 1,
                'weekly' => 7,
                'monthly' => 30,
                'quarterly' => 91,
                'annually' => 365,
                default => 7,
            };

            $cursor = $schedule->next_due_at->copy();

            // If next_due is after range, walk backwards to find first occurrence in range
            while ($cursor->gt($rangeEnd)) {
                $cursor->subDays($intervalDays);
            }
            // Walk backwards to find the earliest occurrence in range
            while ($cursor->copy()->subDays($intervalDays)->gte($rangeStart)) {
                $cursor->subDays($intervalDays);
            }

            while ($cursor->lte($rangeEnd)) {
                if ($cursor->gte($rangeStart)) {
                    $dateStr = $cursor->format('Y-m-d');
                    $hasEvent = $maintenanceEvents->contains(
                        fn ($e) => $e->schedule_id === $schedule->id
                            && $e->scheduled_at->format('Y-m-d') === $dateStr
                    );

                    if (! $hasEvent) {
                        $time = $schedule->preferred_time ?? '06:00';
                        $scheduledAt = $cursor->copy()->setTimeFromTimeString($time);
                        $virtual = new MaintenanceEvent([
                            'title' => $schedule->name,
                            'event_type' => $schedule->event_type,
                            'status' => 'pending',
                            'line_id' => $schedule->line_id,
                            'workstation_id' => $schedule->workstation_id,
                            'schedule_id' => $schedule->id,
                            'scheduled_at' => $scheduledAt,
                            'scheduled_end_at' => $scheduledAt->copy()->addHour(),
                            'description' => $schedule->description,
                        ]);
                        $virtual->setRelation('line', $schedule->line);
                        $virtual->setRelation('workstation', $schedule->workstation);
                        $maintenanceEvents->push($virtual);
                    }
                }
                $cursor->addDays($intervalDays);
            }
        }

        return $maintenanceEvents;
    }

    private function flattenLines($lines): array
    {
        return $lines->map(fn ($l) => [
            'id' => $l->id,
            'name' => $l->name,
            'code' => $l->code,
            // Orders the line runs at once; the board's overlap marks honour it.
            'max_parallel_orders' => $l->parallelOrderCapacity(),
        ])->values()->all();
    }

    private function loadSettings(): array
    {
        $keys = [
            'schedule_view_mode',
            'schedule_shifts_per_day',
            'schedule_show_weekends',
            'schedule_slot_minutes',
            'realtime_mode',
        ];

        return DB::table('system_settings')
            ->whereIn('key', $keys)
            ->pluck('value', 'key')
            ->toArray();
    }

    private function calculateDateRange(string $viewMode, Carbon $startDate): array
    {
        return match ($viewMode) {
            'daily', 'hourly' => [
                $startDate->copy()->startOfDay(),
                $startDate->copy()->endOfDay(),
            ],
            'monthly' => [
                $startDate->copy()->startOfMonth(),
                $startDate->copy()->addMonths(2)->endOfMonth(),
            ],
            // Weekly: the board renders exactly the one week starting at
            // $startDate, so ship only that week's orders (nav moves week-by-week).
            // Shipping the full horizon left later-week orders with no column.
            default => [
                $startDate->copy(),
                $startDate->copy()->endOfWeek()->endOfDay(),
            ],
        };
    }
}
