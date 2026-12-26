<?php

namespace App\Policies;

use App\Models\Attachment;
use App\Models\Batch;
use App\Models\Issue;
use App\Models\Line;
use App\Models\MaintenanceEvent;
use App\Models\User;
use App\Models\WorkOrder;

/**
 * An attachment is only as visible as the record it hangs on: whoever may see
 * the work order, batch, issue or maintenance event may see its files, and
 * nobody else. Lookups go through the tenant-scoped models, so a record of
 * another tenant simply isn't found.
 */
class AttachmentPolicy
{
    public function viewAny(User $u, string $entityType, int $entityId): bool
    {
        return $this->canSeeEntity($u, $entityType, $entityId);
    }

    public function view(User $u, Attachment $a): bool
    {
        return $this->canSeeEntity($u, (string) $a->entity_type, (int) $a->entity_id);
    }

    public function create(User $u, string $entityType, int $entityId): bool
    {
        return $u->hasAnyRole(['Admin', 'Supervisor', 'Operator'])
            && $this->canSeeEntity($u, $entityType, $entityId);
    }

    public function delete(User $u, Attachment $a): bool
    {
        if (! $this->view($u, $a)) {
            return false;
        }

        return $u->hasAnyRole(['Admin', 'Supervisor']) || $a->uploaded_by_id === $u->id;
    }

    private function canSeeEntity(User $u, string $entityType, int $entityId): bool
    {
        return match ($entityType) {
            'work_order' => $this->canSeeWorkOrder($u, WorkOrder::find($entityId)),
            'batch' => $this->canSeeWorkOrder($u, WorkOrder::find(Batch::whereKey($entityId)->value('work_order_id'))),
            'issue' => ($issue = Issue::find($entityId)) !== null && $u->can('view', $issue),
            'maintenance_event' => $this->canSeeMaintenanceEvent($u, MaintenanceEvent::find($entityId)),
            default => false,
        };
    }

    private function canSeeWorkOrder(User $u, ?WorkOrder $workOrder): bool
    {
        return $workOrder !== null && $u->can('view', $workOrder);
    }

    private function canSeeMaintenanceEvent(User $u, ?MaintenanceEvent $event): bool
    {
        if ($event === null) {
            return false;
        }

        // The event's line carries the tenant; one of another tenant isn't found.
        if ($event->line_id && ! Line::whereKey($event->line_id)->exists()) {
            return false;
        }

        if ($u->hasAnyRole(['Admin', 'Supervisor']) || $event->assigned_to_id === $u->id) {
            return true;
        }

        return $event->line_id !== null
            && $u->lines()->where('lines.id', $event->line_id)->exists();
    }
}
