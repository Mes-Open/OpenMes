<?php

namespace App\Sync;

use App\Events\OperatorLineChanged;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Issue;
use App\Models\QualityControlTask;
use App\Models\ScrapEntry;
use App\Models\WorkOrder;
use App\Models\WorkOrderStop;
use App\Models\Workstation;
use App\Support\ProductionRules;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Keep relational operator pages current, including changes with no order counter update. */
class OperatorLineBroadcaster
{
    private static array $queued = [];

    /** Changed orders awaiting the commit: order id => step workstations seen on the way. */
    private static array $routed = [];

    public static function boot(): void
    {
        foreach ([WorkOrder::class, Batch::class, BatchStep::class, Issue::class, ScrapEntry::class, QualityControlTask::class, WorkOrderStop::class] as $model) {
            foreach (['created', 'updated', 'deleted', 'restored'] as $event) {
                if ($event === 'restored' && ! method_exists($model, 'restored')) {
                    continue;
                }
                $model::{$event}(function ($row) {
                    $order = match (true) {
                        $row instanceof WorkOrder => $row,
                        $row instanceof BatchStep => $row->batch?->workOrder,
                        $row instanceof QualityControlTask => $row->workOrder ?? $row->batch?->workOrder,
                        default => $row->workOrder,
                    };
                    self::nudge($order?->line_id);
                    if ($row instanceof WorkOrder && $row->wasChanged('line_id')) {
                        self::nudge($row->getOriginal('line_id'));
                    }
                    self::nudgeRoutedLines($row, $order);
                });
            }
        }
        Event::listen(TransactionRolledBack::class, fn () => self::$queued = self::$routed = []);
    }

    /**
     * With workstation routing on, an order is also worked from workstations of
     * other lines, whose queues and order pages listen on their own line. Any
     * change to the order or its steps, issues, scrap... shows on those pages,
     * so every line the order passes through is nudged: the workstations of its
     * process snapshot and those its batch steps were actually given (a step
     * can get one later), plus the one a step has just been moved off.
     *
     * Worked out once per order after the commit, not for every changed row.
     */
    private static function nudgeRoutedLines(object $row, ?WorkOrder $order): void
    {
        if (! $order) {
            return;
        }

        $orderId = $order->getKey();
        $first = ! isset(self::$routed[$orderId]);
        self::$routed[$orderId] = [
            ...(self::$routed[$orderId] ?? []),
            ...($row instanceof BatchStep ? [$row->workstation_id, $row->getOriginal('workstation_id')] : []),
        ];
        if (! $first) {
            return;
        }

        DB::afterCommit(function () use ($order, $orderId) {
            $stationIds = self::$routed[$orderId] ?? [];
            unset(self::$routed[$orderId]);
            try {
                foreach (self::routedLines($order, $stationIds) as $lineId) {
                    self::nudge($lineId);
                }
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /** @return list<int> */
    private static function routedLines(WorkOrder $order, array $stationIds): array
    {
        // Read every time: a memo would outlive a settings change in a
        // long-running worker.
        if (! ProductionRules::workstationRoutingEnabled()) {
            return [];
        }

        $stationIds = [
            ...$stationIds,
            ...array_column($order->process_snapshot['steps'] ?? [], 'workstation_id'),
            ...BatchStep::whereIn('batch_id', Batch::where('work_order_id', $order->getKey())->select('id'))
                ->whereNotNull('workstation_id')->distinct()->pluck('workstation_id')->all(),
        ];

        return Workstation::whereIn('id', array_values(array_unique(array_filter(array_map('intval', $stationIds)))))
            ->where('line_id', '!=', $order->line_id)
            ->distinct()
            ->pluck('line_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private static function nudge(?int $lineId): void
    {
        if (! $lineId || isset(self::$queued[$lineId])) {
            return;
        }
        self::$queued[$lineId] = true;
        DB::afterCommit(function () use ($lineId) {
            unset(self::$queued[$lineId]);
            try {
                event(new OperatorLineChanged($lineId));
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }
}
