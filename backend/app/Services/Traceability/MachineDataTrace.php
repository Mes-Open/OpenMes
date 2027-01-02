<?php

namespace App\Services\Traceability;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\MachineConnection;
use App\Models\MachineEvent;
use App\Models\WorkOrder;
use App\Models\Workstation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What the machines recorded while an order or a batch was being made.
 *
 * Machine events carry the work order, batch and step that were running on
 * their workstation when the machine reported them (ProductionContextResolver).
 * This reads them back for the traceability console:
 *
 *   devices   - every connection and workstation that sent data, with its
 *               current link status, first and last signal, good and reject
 *               counts, and the longest silence inside one running step
 *   telemetry - one row per measured value (temperature, pressure...):
 *               samples, min, max, average and the last reading
 *   alarms    - the alarms raised, newest first
 *   states    - the state changes (running, idle, fault...), newest first
 *
 * Events are streamed once, oldest first, so memory stays flat however long
 * the order ran; the lists are capped, the totals are not.
 */
class MachineDataTrace
{
    /** Rows kept per list (alarms, state changes). */
    public const LIST_LIMIT = 100;

    /** Events read per trace; beyond it the summary is marked partial. */
    public const EVENT_LIMIT = 200_000;

    public function forWorkOrder(WorkOrder $workOrder): array
    {
        $batchIds = Batch::withTrashed()->where('work_order_id', $workOrder->getKey())->pluck('id');

        return $this->trace(
            MachineEvent::query()->where('work_order_id', $workOrder->getKey()),
            $this->stepLabels(BatchStep::withTrashed()->whereIn('batch_id', $batchIds), withBatch: true),
        );
    }

    public function forBatch(Batch $batch): array
    {
        // By step: batch_step_id is indexed, batch_id is not, and every event
        // with a batch carries its step too.
        $labels = $this->stepLabels(BatchStep::withTrashed()->where('batch_id', $batch->getKey()), withBatch: false);

        return $this->trace(MachineEvent::query()->whereIn('batch_step_id', array_keys($labels)), $labels);
    }

    /**
     * "#2 · 3. Pressing" per step id, so the event stream needs no joins.
     *
     * @param  Builder<BatchStep>  $steps
     * @return array<int, string>
     */
    private function stepLabels(Builder $steps, bool $withBatch): array
    {
        return $steps->with(['batch' => fn ($q) => $q->withTrashed()->select('id', 'batch_number')])
            ->get(['id', 'batch_id', 'step_number', 'name'])
            ->mapWithKeys(fn (BatchStep $s) => [$s->id => ($withBatch && $s->batch ? '#'.$s->batch->batch_number.' · ' : '').$s->step_number.'. '.$s->name])
            ->all();
    }

    /**
     * @param  Builder<MachineEvent>  $query
     * @param  array<int, string>  $stepLabels
     */
    private function trace(Builder $query, array $stepLabels): array
    {
        $devices = [];
        $telemetry = [];
        $alarms = [];
        $states = [];
        $alarmTotal = 0;
        $stateTotal = 0;
        $read = 0;
        $truncated = false;

        // cursor(), not lazy(): ordered by time, offset pages would get slower
        // the further they go.
        $events = $query
            ->select([
                'id', 'workstation_id', 'machine_connection_id', 'event_type', 'state_from', 'state_to',
                'payload', 'event_timestamp', 'batch_id', 'batch_step_id',
            ])
            ->orderBy('event_timestamp')
            ->orderBy('id')
            ->cursor();

        foreach ($events as $event) {
            if (++$read > self::EVENT_LIMIT) {
                $truncated = true;
                break;
            }

            $at = $event->event_timestamp;
            $key = ($event->machine_connection_id ?? 0).':'.($event->workstation_id ?? 0);
            $device = $devices[$key] ??= [
                'connection_id' => $event->machine_connection_id,
                'workstation_id' => $event->workstation_id,
                'events' => 0,
                'good' => 0.0,
                'reject' => 0.0,
                'first_at' => $at,
                'last_at' => $at,
                'longest_gap_seconds' => 0,
                'last_step_id' => $event->batch_step_id,
            ];
            // Silence counts only inside one step: the hour between two batches,
            // or between this station's step and the next one, is not a gap.
            if ($device['last_step_id'] === $event->batch_step_id) {
                $gap = (int) $device['last_at']->diffInSeconds($at, true);
                $device['longest_gap_seconds'] = max($device['longest_gap_seconds'], $gap);
            }
            $device['last_step_id'] = $event->batch_step_id;
            $device['last_at'] = $at;
            $device['events']++;

            $payload = is_array($event->payload) ? $event->payload : [];
            $step = $event->batch_step_id ? ($stepLabels[$event->batch_step_id] ?? null) : null;

            switch ($event->event_type) {
                case MachineEvent::TYPE_COUNTER:
                    $kind = MachineEvent::counterKind($payload);
                    if ($kind !== null && is_numeric($payload['delta'] ?? null)) {
                        $device[$kind] += (float) $payload['delta'];
                    }
                    break;

                case MachineEvent::TYPE_TELEMETRY:
                    foreach ($payload as $tag => $value) {
                        $this->addSample($telemetry, $key, (string) $tag, $value, $at);
                    }
                    break;

                case MachineEvent::TYPE_ALARM:
                    $alarmTotal++;
                    $alarms[] = [
                        'at' => $at,
                        'device' => $key,
                        'tag' => isset($payload['tag']) ? (string) $payload['tag'] : null,
                        'value' => $this->scalar($payload['value'] ?? null),
                        'step' => $step,
                    ];
                    // Newest are what we keep: drop the oldest once over the cap.
                    if (count($alarms) > self::LIST_LIMIT) {
                        array_shift($alarms);
                    }
                    break;

                case MachineEvent::TYPE_STATE_CHANGE:
                    $stateTotal++;
                    $states[] = [
                        'at' => $at,
                        'device' => $key,
                        'from' => $event->state_from,
                        'to' => $event->state_to,
                        'step' => $step,
                    ];
                    if (count($states) > self::LIST_LIMIT) {
                        array_shift($states);
                    }
                    break;
            }

            $devices[$key] = $device;
        }

        $names = $this->deviceNames($devices);
        $deviceName = fn (string $key) => $names[$key] ?? ['connection' => null, 'workstation' => null];

        return [
            'devices' => array_values(array_map(fn ($d, $key) => [
                ...$deviceName($key),
                'events' => $d['events'],
                'good' => $d['good'],
                'reject' => $d['reject'],
                'first_at' => $this->stamp($d['first_at']),
                'last_at' => $this->stamp($d['last_at']),
                'longest_gap_seconds' => $d['longest_gap_seconds'],
            ], $devices, array_keys($devices))),
            'telemetry' => array_values(array_map(fn ($t) => [
                ...$deviceName($t['device']),
                'tag' => $t['tag'],
                'samples' => $t['samples'],
                'numeric' => $t['numeric'] > 0,
                'min' => $t['numeric'] > 0 ? round($t['min'], 4) : null,
                'max' => $t['numeric'] > 0 ? round($t['max'], 4) : null,
                'avg' => $t['numeric'] > 0 ? round($t['sum'] / $t['numeric'], 4) : null,
                'last' => $t['last'],
                'last_at' => $this->stamp($t['last_at']),
            ], $telemetry)),
            'alarms' => array_map(fn ($a) => $this->listRow($a, $deviceName), array_reverse($alarms)),
            'alarms_total' => $alarmTotal,
            'states' => array_map(fn ($s) => $this->listRow($s, $deviceName), array_reverse($states)),
            'states_total' => $stateTotal,
            'events_total' => min($read, self::EVENT_LIMIT),
            'truncated' => $truncated,
        ];
    }

    /** An alarm or state row with its device key swapped for names. */
    private function listRow(array $row, \Closure $deviceName): array
    {
        $device = $row['device'];
        unset($row['device']);

        return [...$row, ...$deviceName($device), 'at' => $this->stamp($row['at'])];
    }

    private function addSample(array &$telemetry, string $device, string $tag, mixed $value, Carbon $at): void
    {
        $row = $telemetry[$device.'|'.$tag] ??= [
            'device' => $device, 'tag' => $tag, 'samples' => 0, 'numeric' => 0,
            'min' => null, 'max' => null, 'sum' => 0.0, 'last' => null, 'last_at' => $at,
        ];
        $row['samples']++;
        $row['last'] = $this->scalar($value);
        $row['last_at'] = $at;

        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            $n = (float) $value;
            $row['numeric']++;
            $row['sum'] += $n;
            $row['min'] = $row['min'] === null ? $n : min($row['min'], $n);
            $row['max'] = $row['max'] === null ? $n : max($row['max'], $n);
        }

        $telemetry[$device.'|'.$tag] = $row;
    }

    /**
     * Connection and workstation names, and the connection's live status, for
     * every device key - two queries for the whole trace.
     *
     * @return array<string, array{connection: ?array, workstation: ?string}>
     */
    private function deviceNames(array $devices): array
    {
        $connections = MachineConnection::query()
            ->whereKey(array_filter(array_column($devices, 'connection_id')))
            ->get(['id', 'name', 'protocol', 'status', 'is_active'])
            ->keyBy('id');
        $workstations = Workstation::query()
            ->whereKey(array_filter(array_column($devices, 'workstation_id')))
            ->pluck('name', 'id');

        $names = [];
        foreach ($devices as $key => $d) {
            $c = $d['connection_id'] ? $connections->get($d['connection_id']) : null;
            $names[$key] = [
                'connection' => $c ? [
                    'name' => $c->name,
                    'protocol' => $c->protocol,
                    'status' => $status = $c->liveStatus(),
                    'status_color' => match ($status) {
                        MachineConnection::STATUS_CONNECTED => 'green',
                        MachineConnection::STATUS_CONNECTING => 'yellow',
                        MachineConnection::STATUS_ERROR => 'red',
                        default => 'slate',
                    },
                ] : null,
                'workstation' => $d['workstation_id'] ? $workstations->get($d['workstation_id']) : null,
            ];
        }

        return $names;
    }

    /** A payload value as something a table cell can show. */
    private function scalar(mixed $value): string|int|float|bool|null
    {
        if ($value === null || is_scalar($value)) {
            return is_string($value) ? mb_substr($value, 0, 120) : $value;
        }

        return mb_substr((string) json_encode($value), 0, 120);
    }

    private function stamp(?Carbon $at): ?string
    {
        return $at?->format('Y-m-d H:i:s');
    }
}
