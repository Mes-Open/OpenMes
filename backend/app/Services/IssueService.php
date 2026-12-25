<?php

namespace App\Services;

use App\Enums\IssueDisposition;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Issue;
use App\Models\Line;
use App\Models\ScrapEntry;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Production\DowntimeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class IssueService
{
    /**
     * Resolved when needed rather than injected: DowntimeService depends on
     * QualityTriggerService, which depends on this service, so constructor
     * injection would be a container cycle.
     */
    private function downtimes(): DowntimeService
    {
        return app(DowntimeService::class);
    }

    /**
     * Create a new issue and optionally block the work order.
     *
     * @throws \DomainException when it names a step of a deleted batch (#478)
     */
    public function createIssue(array $data): Issue
    {
        return DB::transaction(function () use ($data) {
            if (isset($data['batch_step_id'])) {
                BatchStep::find($data['batch_step_id'])?->batch?->guardNotDeleted();
            }

            // Set reported_at timestamp
            $data['reported_at'] = now();
            $data['status'] = Issue::STATUS_OPEN;

            // Create the issue
            $issue = Issue::create($data);

            // If this is a blocking issue, block the work order
            if ($issue->blocks_work_order) {
                $this->blockWorkOrder($issue->work_order_id);
            }

            Log::info('Issue created', [
                'issue_id' => $issue->id,
                'work_order_id' => $issue->work_order_id,
                'is_blocking' => $issue->blocks_work_order,
            ]);

            return $issue->load(['issueType', 'reportedBy', 'workOrder', 'batchStep']);
        });
    }

    /**
     * File an issue whose effect on production was chosen by the reporter
     * (the Issues page) rather than taken from its type: it either stops the
     * work order's line (or one machine on it), or records scrap against the
     * order, or neither.
     *
     * @param  array{downtime_reason_id: int, workstation_id: int|null}|null  $lineBlock  set when the effect is blocking the line
     * @param  array{scrap_reason_id: int, quantity: float|string}|null  $scrap  set when the effect is scrap
     */
    public function reportWithEffect(array $data, ?array $lineBlock, ?array $scrap, int $userId): Issue
    {
        if ($lineBlock !== null && $scrap !== null) {
            throw new \InvalidArgumentException(__('An issue either blocks the line or records scrap, not both.'));
        }

        return DB::transaction(function () use ($data, $lineBlock, $scrap, $userId) {
            $issue = Issue::create([
                ...$data,
                'blocks_work_order' => $lineBlock !== null,
                'blocks_line' => $lineBlock !== null,
                'status' => Issue::STATUS_OPEN,
                'reported_by_id' => $userId,
                'reported_at' => now(),
            ]);

            if ($lineBlock !== null) {
                $this->blockLine($issue, $lineBlock, $userId);
            }

            if ($scrap !== null) {
                ScrapEntry::create([
                    'work_order_id' => $issue->work_order_id,
                    'issue_id' => $issue->id,
                    'scrap_reason_id' => $scrap['scrap_reason_id'],
                    'quantity' => $scrap['quantity'],
                    'shift_id' => Shift::current($issue->workOrder->line_id)?->id,
                    'notes' => $issue->title,
                    'reported_by' => $userId,
                    'reported_at' => now(),
                ]);

                // The material is already written off, so the non-conformance
                // decision is made: no separate disposition step is needed.
                $issue->update([
                    'disposition' => IssueDisposition::Scrap->value,
                    'non_conforming_qty' => $scrap['quantity'],
                    'disposition_by_id' => $userId,
                    'disposition_at' => now(),
                ]);
            }

            Log::info('Issue created', [
                'issue_id' => $issue->id,
                'work_order_id' => $issue->work_order_id,
                'blocks_line' => $lineBlock !== null,
                'workstation_id' => $lineBlock['workstation_id'] ?? null,
                'scrap_qty' => $scrap['quantity'] ?? null,
            ]);

            return $issue;
        });
    }

    /**
     * Stop the issue's line: open a stop on it (or on the chosen machine) and
     * hold every running order there in BLOCKED until the issue is resolved.
     *
     * @param  array{downtime_reason_id: int, workstation_id: int|null}  $lineBlock
     */
    private function blockLine(Issue $issue, array $lineBlock, int $userId): void
    {
        $line = Line::findOrFail($issue->workOrder->line_id);

        $downtime = $this->downtimes()->start(
            line: $line,
            reasonId: (int) $lineBlock['downtime_reason_id'],
            user: User::findOrFail($userId),
            workstationId: $lineBlock['workstation_id'] ?? null,
            notes: $issue->title,
        );

        $issue->update(['production_downtime_id' => $downtime->id]);

        WorkOrder::where('line_id', $line->id)
            ->whereIn('status', WorkOrder::BLOCKABLE_STATUSES)
            ->pluck('id')
            ->each(fn (int $id) => $this->blockWorkOrder($id));
    }

    /**
     * Undo what a resolved issue was holding: end the line stop it opened and
     * release the orders it blocked, unless another open issue still holds them.
     */
    public function releaseAfterResolve(Issue $issue): void
    {
        if ($issue->blocks_line && $issue->productionDowntime) {
            $downtime = $issue->productionDowntime;

            if ($downtime->isActive()) {
                $this->downtimes()->stop($downtime);
            }

            WorkOrder::where('line_id', $downtime->line_id)
                ->where('status', WorkOrder::STATUS_BLOCKED)
                ->pluck('id')
                ->each(fn (int $id) => $this->checkAndUnblockWorkOrder($id));
        }

        // Its own order too, which may have moved to another line since.
        if ($issue->blocks_work_order && $issue->work_order_id) {
            $this->checkAndUnblockWorkOrder($issue->work_order_id);
        }
    }

    /**
     * Acknowledge an issue.
     */
    public function acknowledgeIssue(Issue $issue, int $userId): Issue
    {
        if (! in_array($issue->status, [Issue::STATUS_OPEN])) {
            throw new \InvalidArgumentException(__('Only OPEN issues can be acknowledged'));
        }

        return DB::transaction(function () use ($issue, $userId) {
            $issue->update([
                'status' => Issue::STATUS_ACKNOWLEDGED,
                'acknowledged_at' => now(),
                'assigned_to_id' => $userId,
            ]);

            Log::info('Issue acknowledged', [
                'issue_id' => $issue->id,
                'acknowledged_by' => $userId,
            ]);

            return $issue->fresh(['issueType', 'reportedBy', 'assignedTo', 'workOrder', 'batchStep']);
        });
    }

    /**
     * Resolve an issue (mark as fixed but not yet verified).
     */
    public function resolveIssue(Issue $issue, ?string $resolutionNotes = null): Issue
    {
        if (! in_array($issue->status, [Issue::STATUS_OPEN, Issue::STATUS_ACKNOWLEDGED])) {
            throw new \InvalidArgumentException(__('Only OPEN or ACKNOWLEDGED issues can be resolved'));
        }

        return DB::transaction(function () use ($issue, $resolutionNotes) {
            $issue->update([
                'status' => Issue::STATUS_RESOLVED,
                'resolved_at' => now(),
                'resolution_notes' => $resolutionNotes,
            ]);

            // Release the work order (or the whole line) this issue was holding.
            $this->releaseAfterResolve($issue);

            Log::info('Issue resolved', [
                'issue_id' => $issue->id,
                'work_order_id' => $issue->work_order_id,
            ]);

            return $issue->fresh(['issueType', 'reportedBy', 'assignedTo', 'workOrder', 'batchStep']);
        });
    }

    /**
     * Close an issue (final state).
     */
    public function closeIssue(Issue $issue): Issue
    {
        if ($issue->status !== Issue::STATUS_RESOLVED) {
            throw new \InvalidArgumentException(__('Only RESOLVED issues can be closed'));
        }

        // Closure gate: every corrective/preventive action must be verified.
        if ($issue->hasUnverifiedActions()) {
            throw new \DomainException(__('Cannot close: all corrective/preventive actions must be verified first.'));
        }

        return DB::transaction(function () use ($issue) {
            $issue->update([
                'status' => Issue::STATUS_CLOSED,
                'closed_at' => now(),
            ]);

            Log::info('Issue closed', [
                'issue_id' => $issue->id,
            ]);

            return $issue->fresh(['issueType', 'reportedBy', 'assignedTo', 'workOrder', 'batchStep']);
        });
    }

    /**
     * Set the non-conformance disposition on an issue (#11). Records who decided
     * and when, alongside the non-conforming quantity, root cause, containment
     * action and responsibility source.
     */
    public function setDisposition(Issue $issue, array $data, int $userId): Issue
    {
        return DB::transaction(function () use ($issue, $data, $userId) {
            $issue->update([
                'disposition' => $data['disposition'],
                'non_conforming_qty' => $data['non_conforming_qty'] ?? $issue->non_conforming_qty,
                'root_cause' => $data['root_cause'] ?? $issue->root_cause,
                'containment_action' => $data['containment_action'] ?? $issue->containment_action,
                'nc_source' => $data['nc_source'] ?? $issue->nc_source,
                'disposition_by_id' => $userId,
                'disposition_at' => now(),
            ]);

            Log::info('Issue disposition set', [
                'issue_id' => $issue->id,
                'disposition' => $issue->disposition,
                'by' => $userId,
            ]);

            return $issue->fresh(['issueType', 'reportedBy', 'assignedTo', 'workOrder', 'dispositionBy']);
        });
    }

    /**
     * Block a work order, remembering the status the block replaces so
     * unblocking can put it back.
     */
    public function blockWorkOrder(int $workOrderId): void
    {
        $workOrder = WorkOrder::findOrFail($workOrderId);

        // Already blocked, finished, or held by a stop of its own: leave it.
        if (in_array($workOrder->status, WorkOrder::BLOCKABLE_STATUSES, true)) {
            $workOrder->update([
                'status_before_block' => $workOrder->status,
                'status' => WorkOrder::STATUS_BLOCKED,
            ]);

            Log::info('Work order blocked due to issue', [
                'work_order_id' => $workOrderId,
            ]);
        }
    }

    /**
     * Check if work order should be unblocked (no more blocking issues).
     */
    public function checkAndUnblockWorkOrder(int $workOrderId): void
    {
        // Deleted: nothing to release. A module can also hide orders from some
        // people. It must then refuse to resolve an issue that still holds a
        // hidden one, as only it knows who may change it.
        // Only process if currently blocked
        if (WorkOrder::find($workOrderId)?->status !== WorkOrder::STATUS_BLOCKED) {
            return;
        }

        DB::transaction(function () use ($workOrderId) {
            // Read again under the lock: the order may have been called off
            // meanwhile, which returned its material. It stays called off.
            $workOrder = WorkOrder::whereKey($workOrderId)->lockForUpdate()->first();
            if ($workOrder?->status !== WorkOrder::STATUS_BLOCKED) {
                return;
            }

            // Check if there are any remaining blocking issues
            // ...on the order itself, or holding its whole line stopped.
            $hasBlockingIssues = Issue::where('work_order_id', $workOrderId)->blocking()->exists()
                || ($workOrder->line_id !== null && Issue::blockingLine($workOrder->line_id)->exists());

            if (! $hasBlockingIssues) {
                // Put back what the block replaced. Orders blocked before that was
                // recorded fall back to guessing from the batches: IN_PROGRESS once
                // one has run or is running, otherwise PENDING.
                $newStatus = $workOrder->status_before_block
                    ?? ($workOrder->batches()->whereIn('status', [Batch::STATUS_IN_PROGRESS, Batch::STATUS_DONE])->exists()
                        ? WorkOrder::STATUS_IN_PROGRESS
                        : WorkOrder::STATUS_PENDING);

                $workOrder->update([
                    'status' => $newStatus,
                    'status_before_block' => null,
                ]);

                Log::info('Work order unblocked', [
                    'work_order_id' => $workOrderId,
                    'new_status' => $newStatus,
                ]);
            }
        });
    }

    /**
     * Get all issues for a work order.
     */
    public function getWorkOrderIssues(int $workOrderId, ?string $status = null)
    {
        $query = Issue::where('work_order_id', $workOrderId)
            ->with(['issueType', 'reportedBy', 'assignedTo', 'batchStep'])
            ->orderBy('reported_at', 'desc');

        if ($status) {
            $query->status($status);
        }

        return $query->get();
    }

    /**
     * Get all issues for a line.
     */
    public function getLineIssues(int $lineId, ?string $status = null)
    {
        $query = Issue::whereHas('workOrder', function ($q) use ($lineId) {
            $q->where('line_id', $lineId);
        })
            ->with(['issueType', 'reportedBy', 'assignedTo', 'workOrder', 'batchStep'])
            ->orderBy('reported_at', 'desc');

        if ($status) {
            $query->status($status);
        }

        return $query->get();
    }

    /**
     * Get statistics for a line's issues.
     */
    public function getLineIssueStats(int $lineId): array
    {
        $issues = Issue::whereHas('workOrder', function ($q) use ($lineId) {
            $q->where('line_id', $lineId);
        })->get();

        return [
            'total' => $issues->count(),
            'open' => $issues->where('status', Issue::STATUS_OPEN)->count(),
            'acknowledged' => $issues->where('status', Issue::STATUS_ACKNOWLEDGED)->count(),
            'resolved' => $issues->where('status', Issue::STATUS_RESOLVED)->count(),
            'closed' => $issues->where('status', Issue::STATUS_CLOSED)->count(),
            'blocking' => $issues->filter(fn ($i) => $i->isBlocking())->count(),
        ];
    }
}
