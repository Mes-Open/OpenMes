<?php

namespace App\Services\ProcessTemplate;

use App\Models\AuditLog;

/**
 * One entry of a process template's change history (TemplateHistory) as the
 * template page shows it: a sentence in the viewer's language ("Step 2 "Fill"
 * deleted"), the step it happened on, and one line per changed field with the
 * old and new value.
 *
 * Entries written by the web controller before the model recorded them
 * (template_step.added / .updated / .deleted, flat step fields) are shown too.
 */
class TemplateHistoryPresenter
{
    private const MAX_TEXT = 120;

    /** Field => label (English key, translated on output). */
    private const FIELD_LABELS = [
        'name' => 'Name',
        'instruction' => 'Instruction',
        'workstation_id' => 'Workstation',
        'workstation_type_id' => 'Workstation type',
        'process_segment_id' => 'Process segment',
        'estimated_duration_minutes' => 'Estimated duration (min)',
        'setup_time_minutes' => 'Setup time (min)',
        'run_time_per_unit_minutes' => 'Run time per unit (min)',
        'required_operators' => 'Required operators',
        'min_duration_minutes' => 'Minimum duration (min)',
        'requires_confirmation' => 'Requires confirmation',
        'quantity_entry' => 'Quantity entry',
        'is_optional' => 'Optional',
        'kind' => 'Kind',
        'label' => 'Label',
        'is_required' => 'Required',
        'key' => 'Key',
        'value_type' => 'Value type',
        'unit' => 'Unit',
        'options' => 'Options',
        'title' => 'Title',
        'media_type' => 'Media type',
        'original_name' => 'File',
        'caption' => 'Caption',
        'material_id' => 'Material',
        'product_type_id' => 'Product',
        'quantity_per_unit' => 'Quantity per unit',
        'per' => 'Per',
        'scrap_percentage' => 'Scrap %',
        'template_step_id' => 'Step',
        'is_active' => 'Active',
        'ideal_cycle_minutes' => 'Ideal cycle (min)',
    ];

    /** Entries of the old controller shape carry these bookkeeping fields too. */
    private const LEGACY_IGNORED = ['id', 'step_number', 'parameters', 'config', 'variant_group', 'is_default_variant'];

    /**
     * @return array{id: int, at: string|null, user: string, summary: string, context: string|null, changes: list<array{field: string, from: string|null, to: string|null}>}
     */
    public function present(AuditLog $entry): array
    {
        [$subject, $event] = array_pad(explode('.', $entry->action, 2), 2, '');
        $before = $entry->before_state ?? [];
        $after = $entry->after_state ?? [];

        if ($entry->action === 'template_steps.reordered') {
            [$summary, $context, $changes] = [__('Step order changed'), null, [[
                'field' => __('Order'),
                'from' => implode(' → ', array_values($before)),
                'to' => implode(' → ', array_values($after)),
            ]]];
        } elseif ($this->isLegacy($subject, $before, $after)) {
            [$summary, $context, $changes] = $this->presentLegacy($event, $before, $after);
        } else {
            [$summary, $context, $changes] = $this->presentEntry($subject, $event, $before, $after);
        }

        return [
            'id' => $entry->id,
            'at' => $entry->created_at?->toIso8601String(),
            'user' => $entry->user?->name ?? __('System'),
            'summary' => $summary,
            'context' => $context,
            'changes' => $changes,
        ];
    }

    /** @return array{0: string, 1: string|null, 2: list<array<string, string|null>>} */
    private function presentEntry(string $subject, string $event, array $before, array $after): array
    {
        // An update is named by what the row was called before it.
        $state = $event === 'created' || $event === 'restored' ? $after : $before;
        $label = (string) ($state['label'] ?? '');
        $step = $state['step'] ?? ($after['step'] ?? null);

        if ($subject === 'template_step') {
            $summary = $this->stepSentence($event, (int) ($step['number'] ?? 0), $label);

            return [$summary, null, $this->fieldChanges($event, $before, $after)];
        }

        if ($subject === 'process_template') {
            $copiedFrom = $after['fields']['copied_from_version'] ?? null;
            $summary = match (true) {
                $event === 'created' && $copiedFrom !== null => __('Created from version :version', ['version' => $copiedFrom]),
                $event === 'created' => __('Template created'),
                $event === 'deleted' => __('Template deleted'),
                $event === 'restored' => __('Template restored'),
                default => __('Template changed'),
            };

            return [$summary, null, $this->fieldChanges($event, $before, $after)];
        }

        $summary = $this->rowSentence($subject, $event, $label);
        $context = $step ? __('Step :number ":name"', ['number' => $step['number'], 'name' => $step['name']]) : null;

        return [$summary, $context, $this->fieldChanges($event, $before, $after)];
    }

    private function stepSentence(string $event, int $number, string $name): string
    {
        $params = ['number' => $number, 'name' => $name];

        return match ($event) {
            'created' => __('Step :number ":name" added', $params),
            'deleted' => __('Step :number ":name" deleted', $params),
            'restored' => __('Step :number ":name" restored', $params),
            default => __('Step :number ":name" changed', $params),
        };
    }

    private function rowSentence(string $subject, string $event, string $label): string
    {
        $params = ['label' => $label];

        // One key per subject and event: the noun's gender decides the verb's
        // form in other languages, so the sentence is not assembled from parts.
        return match ("{$subject}.{$event}") {
            'template_checklist_item.created' => __('Checklist item ":label" added', $params),
            'template_checklist_item.deleted' => __('Checklist item ":label" removed', $params),
            'template_checklist_item.restored' => __('Checklist item ":label" restored', $params),
            'template_checklist_item.updated' => __('Checklist item ":label" changed', $params),
            'template_output.created' => __('Output ":label" added', $params),
            'template_output.deleted' => __('Output ":label" removed', $params),
            'template_output.restored' => __('Output ":label" restored', $params),
            'template_output.updated' => __('Output ":label" changed', $params),
            'template_media.created' => __('Media ":label" added', $params),
            'template_media.deleted' => __('Media ":label" removed', $params),
            'template_media.restored' => __('Media ":label" restored', $params),
            'template_media.updated' => __('Media ":label" changed', $params),
            'template_photo.created' => __('Photo ":label" added', $params),
            'template_photo.deleted' => __('Photo ":label" removed', $params),
            'template_photo.restored' => __('Photo ":label" restored', $params),
            'template_photo.updated' => __('Photo ":label" changed', $params),
            'bom_item.created' => __('BOM line ":label" added', $params),
            'bom_item.deleted' => __('BOM line ":label" removed', $params),
            'bom_item.restored' => __('BOM line ":label" restored', $params),
            'bom_item.updated' => __('BOM line ":label" changed', $params),
            default => __('Template changed'),
        };
    }

    /** @return list<array{field: string, from: string|null, to: string|null}> */
    private function fieldChanges(string $event, array $before, array $after): array
    {
        if ($event !== 'updated') {
            return [];
        }

        $from = $before['fields'] ?? [];
        $to = $after['fields'] ?? [];
        $changes = [];
        foreach (array_keys($from + $to) as $field) {
            // Names stored with the entry win: they are what the rows were called then.
            $changes[] = $this->change(
                $field,
                $before['names'][$field] ?? $from[$field] ?? null,
                $after['names'][$field] ?? $to[$field] ?? null,
                resolve: ! isset($before['names'][$field]) && ! isset($after['names'][$field]),
            );
        }

        return $changes;
    }

    /** @return array{field: string, from: string|null, to: string|null} */
    private function change(string $field, mixed $from, mixed $to, bool $resolve = true): array
    {
        return [
            'field' => __(self::FIELD_LABELS[$field] ?? ucfirst(str_replace('_', ' ', $field))),
            'from' => $this->value($field, $from, $resolve),
            'to' => $this->value($field, $to, $resolve),
        ];
    }

    private function value(string $field, mixed $value, bool $resolve = true): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? __('Yes') : __('No');
        }
        if (is_array($value)) {
            return $this->cut(implode(', ', array_map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v), $value)));
        }

        // Entries without stored names (older ones) resolve the id now.
        $name = $resolve ? TemplateHistory::nameOf($field, $value) : null;

        return $this->cut($name ?? (string) $value);
    }

    private function cut(string $text): string
    {
        return mb_strlen($text) > self::MAX_TEXT ? mb_substr($text, 0, self::MAX_TEXT).'…' : $text;
    }

    /** The old controller entries keep the step's fields at the top level. */
    private function isLegacy(string $subject, array $before, array $after): bool
    {
        return $subject === 'template_step' && ! array_key_exists('fields', $before) && ! array_key_exists('fields', $after);
    }

    /** @return array{0: string, 1: null, 2: list<array<string, string|null>>} */
    private function presentLegacy(string $event, array $before, array $after): array
    {
        $event = $event === 'added' ? 'created' : $event;
        $state = $event === 'created' ? $after : $before;
        $summary = $this->stepSentence($event, (int) ($state['step_number'] ?? 0), (string) ($state['name'] ?? ''));

        $changes = [];
        if ($event === 'updated') {
            foreach (array_keys($before + $after) as $field) {
                if (in_array($field, self::LEGACY_IGNORED, true) || ($before[$field] ?? null) == ($after[$field] ?? null)) {
                    continue;
                }
                $changes[] = $this->change($field, $before[$field] ?? null, $after[$field] ?? null);
            }
        }

        return [$summary, null, $changes];
    }
}
