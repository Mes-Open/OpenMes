<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\EmployeeActivityCustomTypeRequest;
use App\Http\Requests\Api\V1\EmployeeActivityRequest;
use App\Models\EmployeeActivity;
use App\Models\EmployeeActivityCustomType;
use App\Models\Worker;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Tachograph-style employee activity API.
 *
 * Covers:
 *   - CRUD on individual activities
 *   - Per-worker day plan (gap-filled 24h timeline)
 *   - Per-worker month plan (day-keyed strips)
 *   - Team day (stacked tacho rows for all active workers)
 *   - Activity-type catalog (built-in types + tenant custom types)
 */
class EmployeeActivityController extends Controller
{
    // ─────────────────────────────────────────────────────────────────────
    // CRUD
    // ─────────────────────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', EmployeeActivity::class);

        $query = EmployeeActivity::with(['worker:id,code,name', 'workOrder:id,order_no', 'line:id,name'])
            ->tap(fn (Builder $q) => $this->limitToCaller($q, $request))
            ->orderBy('starts_at');

        if ($request->filled('worker_id')) {
            $query->where('worker_id', (int) $request->input('worker_id'));
        }
        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }
        if ($request->filled('date')) {
            $d = Carbon::parse($request->input('date'));
            $query->whereBetween('starts_at', [$d->copy()->startOfDay(), $d->copy()->endOfDay()]);
        } else {
            if ($request->filled('from')) {
                $query->where('starts_at', '>=', Carbon::parse($request->input('from')));
            }
            if ($request->filled('to')) {
                $query->where('starts_at', '<', Carbon::parse($request->input('to')));
            }
        }

        $perPage = max(1, min((int) $request->query('per_page', 100), 500));
        $page = $query->paginate($perPage);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($a) => $this->serialize($a)),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
                'last_page'    => $page->lastPage(),
            ],
        ]);
    }

    public function show(EmployeeActivity $employeeActivity): JsonResponse
    {
        $this->authorize('view', $employeeActivity);

        $employeeActivity->load(['worker:id,code,name', 'workOrder:id,order_no', 'line:id,name']);

        return response()->json(['data' => $this->serialize($employeeActivity)]);
    }

    public function store(EmployeeActivityRequest $request): JsonResponse
    {
        $data = $request->validated();

        $activity = EmployeeActivity::create(array_merge($data, [
            'created_by_id' => $request->user()?->id,
        ]));

        $activity->load(['worker:id,code,name', 'workOrder:id,order_no', 'line:id,name']);

        return response()->json([
            'message' => __('Activity created'),
            'data'    => $this->serialize($activity),
        ], 201);
    }

    public function update(EmployeeActivityRequest $request, EmployeeActivity $employeeActivity): JsonResponse
    {
        $employeeActivity->update($request->validated());
        $employeeActivity->load(['worker:id,code,name', 'workOrder:id,order_no', 'line:id,name']);

        return response()->json([
            'message' => __('Activity updated'),
            'data'    => $this->serialize($employeeActivity->fresh()),
        ]);
    }

    public function destroy(EmployeeActivity $employeeActivity): JsonResponse
    {
        $this->authorize('delete', $employeeActivity);

        $employeeActivity->delete();

        return response()->json(['message' => __('Activity deleted')]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Aggregations the mobile app actually renders
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Single worker's day plan — gap-filled tachograph for the requested date.
     * GET /api/v1/workers/{worker}/day-plan?date=YYYY-MM-DD
     */
    public function dayPlan(Request $request, Worker $worker): JsonResponse
    {
        $this->authorizeWorker($request, $worker);

        $date = $request->filled('date')
            ? Carbon::parse($request->input('date'))
            : Carbon::today();

        $segments = $this->buildDaySegments($worker->id, $date);
        $sums = $this->summarize($segments);

        return response()->json([
            'data' => [
                'worker'     => [
                    'id'              => $worker->id,
                    'code'            => $worker->code,
                    'name'            => $worker->name,
                    'personnel_class' => $worker->personnelClass?->only(['id','code','name']),
                ],
                'date'       => $date->toDateString(),
                'segments'   => $segments,
                'summary'    => $sums,
                'type_meta'  => EmployeeActivity::TYPE_META,
            ],
        ]);
    }

    /**
     * Single worker's month plan — keyed by date, with mini-strip segments
     * suitable for rendering the calendar tachograph cells.
     * GET /api/v1/workers/{worker}/month-plan?month=YYYY-MM
     */
    public function monthPlan(Request $request, Worker $worker): JsonResponse
    {
        $this->authorizeWorker($request, $worker);

        $anchor = $request->filled('month')
            ? Carbon::createFromFormat('Y-m-d', $request->input('month').'-01')
            : Carbon::today()->startOfMonth();

        $monthStart = $anchor->copy()->startOfMonth()->startOfWeek();
        $monthEnd = $anchor->copy()->endOfMonth()->endOfWeek();

        $rows = EmployeeActivity::where('worker_id', $worker->id)
            ->whereBetween('starts_at', [$monthStart, $monthEnd])
            ->orderBy('starts_at')
            ->get()
            ->groupBy(fn ($a) => $a->starts_at->toDateString());

        $days = [];
        $cursor = $monthStart->copy();
        while ($cursor->lte($monthEnd)) {
            $key = $cursor->toDateString();
            $dayRows = $rows->get($key, collect());
            $segments = $this->segmentsFromRows($dayRows, $cursor);
            $sums = $this->summarize($segments);
            $days[] = [
                'date'       => $key,
                'in_month'   => $cursor->month === $anchor->month,
                'is_today'   => $cursor->isToday(),
                'segments'   => $segments,
                'on_duty'    => ($sums['work'] ?? 0) + ($sums['setup'] ?? 0) + ($sums['qc'] ?? 0)
                                + ($sums['maint'] ?? 0) + ($sums['meeting'] ?? 0) + ($sums['training'] ?? 0),
                'productive' => ($sums['work'] ?? 0) + ($sums['setup'] ?? 0) + ($sums['qc'] ?? 0),
            ];
            $cursor->addDay();
        }

        return response()->json([
            'data' => [
                'worker'      => ['id' => $worker->id, 'code' => $worker->code, 'name' => $worker->name],
                'month'       => $anchor->format('Y-m'),
                'month_start' => $monthStart->toDateString(),
                'month_end'   => $monthEnd->toDateString(),
                'days'        => $days,
                'type_meta'   => EmployeeActivity::TYPE_META,
            ],
        ]);
    }

    /**
     * All active workers — stacked tacho rows for a single date.
     * GET /api/v1/employee-activities/team-day?date=YYYY-MM-DD
     */
    public function teamDay(Request $request): JsonResponse
    {
        $this->authorize('viewAny', EmployeeActivity::class);

        $date = $request->filled('date') ? Carbon::parse($request->input('date')) : Carbon::today();

        // personnelClass is attached by an optional module. Eager-loading it
        // unconditionally is a 500 on an installation without it; the rows then
        // simply carry personnel_class: null, which keeps the response shape
        // stable for clients rather than dropping the key.
        $workers = Worker::query()
            ->when(
                Worker::hasModuleRelation('personnelClass'),
                fn ($q) => $q->with('personnelClass:id,code,name'),
            )
            ->where('is_active', true)
            ->when(
                ! $request->user()->can('viewAll', EmployeeActivity::class),
                fn ($q) => $q->whereKey($request->user()->worker_id ?? 0),
            )
            ->orderBy('name')
            ->get();

        $onDutyTypes = ['work', 'setup', 'qc', 'maint', 'training', 'meeting'];

        $rows = $workers->map(function ($w) use ($date, $onDutyTypes) {
            $segments = $this->buildDaySegments($w->id, $date);
            $sums = $this->summarize($segments);
            $onDuty = 0;
            foreach ($onDutyTypes as $t) {
                $onDuty += $sums[$t] ?? 0;
            }
            return [
                'worker'   => [
                    'id'              => $w->id,
                    'code'            => $w->code,
                    'name'            => $w->name,
                    'personnel_class' => $w->personnelClass?->only(['id','code','name']),
                ],
                'segments' => $segments,
                'summary'  => $sums,
                'on_duty'  => $onDuty,
            ];
        });

        return response()->json([
            'data' => [
                'date'      => $date->toDateString(),
                'rows'      => $rows,
                'type_meta' => EmployeeActivity::TYPE_META,
            ],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Catalog
    // ─────────────────────────────────────────────────────────────────────

    public function types(): JsonResponse
    {
        $built = collect(EmployeeActivity::TYPE_META)
            ->map(fn ($meta, $key) => [
                'key'      => $key,
                'label'    => $meta['label'],
                'short'    => $meta['short'],
                'color'    => $meta['color'],
                'custom'   => false,
            ])
            ->values();

        $custom = EmployeeActivityCustomType::where('is_active', true)
            ->orderBy('label')
            ->get()
            ->map(fn ($c) => [
                'key'    => 'custom',
                'code'   => $c->code,
                'label'  => $c->label,
                'short'  => mb_strtoupper(mb_substr($c->code, 0, 3)),
                'color'  => $c->color,
                'icon'   => $c->icon,
                'custom' => true,
            ]);

        return response()->json([
            'data' => [
                'built_in' => $built,
                'custom'   => $custom,
            ],
        ]);
    }

    public function storeCustomType(EmployeeActivityCustomTypeRequest $request): JsonResponse
    {
        $type = EmployeeActivityCustomType::create($request->validated() + ['is_active' => true]);

        return response()->json(['message' => __('Custom type created'), 'data' => $type], 201);
    }

    public function updateCustomType(EmployeeActivityCustomTypeRequest $request, EmployeeActivityCustomType $employeeActivityCustomType): JsonResponse
    {
        $employeeActivityCustomType->update($request->validated());

        return response()->json(['message' => __('Custom type updated'), 'data' => $employeeActivityCustomType->fresh()]);
    }

    public function destroyCustomType(EmployeeActivityCustomType $employeeActivityCustomType): JsonResponse
    {
        $this->authorize('delete', $employeeActivityCustomType);

        $employeeActivityCustomType->delete();

        return response()->json(['message' => __('Custom type deleted')]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────

    private function serialize(EmployeeActivity $a): array
    {
        return [
            'id'             => $a->id,
            'worker_id'      => $a->worker_id,
            'worker'         => $a->relationLoaded('worker') ? $a->worker?->only(['id','code','name']) : null,
            'type'           => $a->type,
            'custom_code'    => $a->custom_code,
            'label'          => $a->label,
            'starts_at'      => $a->starts_at?->toIso8601String(),
            'ends_at'        => $a->ends_at?->toIso8601String(),
            'from'           => $a->starts_at?->format('H:i'),
            'to'             => $a->ends_at?->format('H:i'),
            'duration_min'   => $a->durationMinutes(),
            'work_order_id'  => $a->work_order_id,
            'work_order'     => $a->relationLoaded('workOrder') ? $a->workOrder?->only(['id','order_no']) : null,
            'line_id'        => $a->line_id,
            'line'           => $a->relationLoaded('line') ? $a->line?->only(['id','name']) : null,
            'step_name'      => $a->step_name,
            'notes'          => $a->notes,
            'created_at'     => $a->created_at?->toIso8601String(),
            'updated_at'     => $a->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Admins and supervisors see every worker. Anyone else sees only the
     * worker linked to their own account, and nothing when no worker is
     * linked; a worker_id filter cannot widen that.
     */
    /** Managers may read any worker's plan; anyone else only their own. */
    private function authorizeWorker(Request $request, Worker $worker): void
    {
        $user = $request->user();

        abort_unless(
            $user->can('viewAll', EmployeeActivity::class)
                || ($user->worker_id !== null && $user->worker_id === $worker->id),
            403,
        );
    }

    private function limitToCaller(Builder $query, Request $request): void
    {
        if ($request->user()->can('viewAll', EmployeeActivity::class)) {
            return;
        }

        $query->where('worker_id', $request->user()->worker_id ?? 0);
    }

    /**
     * Build a gap-filled (24h) segment list for a worker on a given day.
     */
    private function buildDaySegments(int $workerId, Carbon $date): array
    {
        $rows = EmployeeActivity::with(['workOrder:id,order_no', 'line:id,name'])
            ->where('worker_id', $workerId)
            ->whereBetween('starts_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->orderBy('starts_at')
            ->get();

        return $this->segmentsFromRows($rows, $date);
    }

    /**
     * Turn an ordered collection of activity rows for a single day into a
     * gap-filled segment list (off blocks fill the holes so the tachograph
     * always covers 00:00 → 24:00).
     */
    private function segmentsFromRows($rows, Carbon $date): array
    {
        $start = $date->copy()->startOfDay();
        $end = $date->copy()->endOfDay()->addSecond();
        $segments = [];
        $cursor = $start->copy();

        foreach ($rows as $row) {
            if ($row->starts_at->gt($cursor)) {
                $segments[] = $this->offSegment($cursor, $row->starts_at);
            }
            $segments[] = [
                'id'            => $row->id,
                'type'          => $row->type,
                'custom_code'   => $row->custom_code,
                'label'         => $row->label,
                'from'          => $row->starts_at->format('H:i'),
                'to'            => $row->ends_at->format('H:i'),
                'duration_min'  => $row->durationMinutes(),
                'work_order'    => $row->workOrder?->only(['id','order_no']),
                'line'          => $row->line?->only(['id','name']),
                'step_name'     => $row->step_name,
                'notes'         => $row->notes,
            ];
            $cursor = $row->ends_at->copy();
        }

        if ($cursor->lt($end->copy()->subSecond())) {
            $segments[] = $this->offSegment($cursor, $end->copy()->subSecond());
        }

        return $segments;
    }

    private function offSegment(Carbon $from, Carbon $to): array
    {
        return [
            'id'           => null,
            'type'         => 'off',
            'custom_code'  => null,
            'label'        => null,
            'from'         => $from->format('H:i'),
            'to'           => $to->format('H:i') === '23:59' ? '24:00' : $to->format('H:i'),
            'duration_min' => max(0, (int) round($from->diffInMinutes($to))),
            'work_order'   => null,
            'line'         => null,
            'step_name'    => null,
            'notes'        => null,
        ];
    }

    /** Total minutes per type. */
    private function summarize(array $segments): array
    {
        $sums = [];
        foreach ($segments as $s) {
            $sums[$s['type']] = ($sums[$s['type']] ?? 0) + ($s['duration_min'] ?? 0);
        }
        return $sums;
    }
}
