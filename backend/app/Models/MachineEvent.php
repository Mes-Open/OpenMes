<?php

namespace App\Models;

use App\Services\Machine\ProductionContextResolver;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Append-only machine event (event store). Recorded for every state change,
 * counter pulse and alarm; supports replay and edge→cloud sync.
 *
 * An event from a workstation is stamped on creation with the work order,
 * batch and step running there when the machine reported it (see
 * ProductionContextResolver). A writer that already knows them may pass them.
 */
class MachineEvent extends Model
{
    use HasFactory;

    public const TYPE_STATE_CHANGE = 'state_change';

    public const TYPE_COUNTER = 'counter';

    public const TYPE_ALARM = 'alarm';

    public const TYPE_TELEMETRY = 'telemetry';

    /**
     * Which output a counter event adds to: 'good', 'reject', or null for a
     * total counter. A total counts good and rejected parts together, so it is
     * not good output: added as good next to the station's good counter, it
     * would roughly double what the station made.
     */
    public static function counterKind(array $payload): ?string
    {
        return match ($payload['kind'] ?? 'good') {
            'reject' => 'reject',
            'total' => null,
            default => 'good',
        };
    }

    protected $fillable = [
        'workstation_id',
        'machine_connection_id',
        'event_type',
        'state_from',
        'state_to',
        'payload',
        'event_timestamp',
        'correlation_id',
        'synced_to_cloud',
        'work_order_id',
        'batch_id',
        'batch_step_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (MachineEvent $event) {
            if (! $event->workstation_id || $event->batch_step_id || $event->work_order_id) {
                return;
            }

            $at = $event->event_timestamp ? Carbon::parse($event->event_timestamp) : now();
            $context = app(ProductionContextResolver::class)->at($event->workstation_id, $at);

            if ($context) {
                $event->forceFill($context);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'event_timestamp' => 'datetime',
            'synced_to_cloud' => 'boolean',
        ];
    }

    public function workstation(): BelongsTo
    {
        return $this->belongsTo(Workstation::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function batchStep(): BelongsTo
    {
        return $this->belongsTo(BatchStep::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(MachineConnection::class, 'machine_connection_id');
    }
}
