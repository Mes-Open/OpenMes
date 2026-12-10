<?php

namespace App\Models\Concerns;

use App\Services\ProcessTemplate\TemplateHistory;

/**
 * For a process template and the rows it is made of: every create, update,
 * delete and restore is written to the template's change history
 * (TemplateHistory). Only the fields the model lists in historyFields() count;
 * an update that changes none of them (a step renumbered by a reorder, a new
 * sort order) writes nothing.
 *
 * The model names its subject (historySubject(), e.g. "template_step") and
 * may override historyLabel() / historyStep().
 */
trait RecordsTemplateHistory
{
    abstract public function historySubject(): string;

    /** @return list<string> */
    abstract public function historyFields(): array;

    public static function bootRecordsTemplateHistory(): void
    {
        static::created(fn ($model) => $model->writeHistory('created', null, $model->historyState($model->trackedValues())));

        static::updated(function ($model) {
            $changed = array_values(array_intersect($model->historyFields(), array_keys($model->getChanges())));
            if ($changed === []) {
                return;
            }
            $before = [];
            $after = [];
            foreach ($changed as $field) {
                $before[$field] = $model->getOriginal($field);
                $after[$field] = $model->getAttribute($field);
            }
            $model->writeHistory('updated', $model->historyState($before, original: true), $model->historyState($after));
        });

        static::deleted(function ($model) {
            // A force delete of a row already in the trash was recorded when it
            // was soft-deleted.
            if (method_exists($model, 'isForceDeleting') && $model->isForceDeleting() && $model->getOriginal('deleted_at') !== null) {
                return;
            }
            $model->writeHistory('deleted', $model->historyState($model->trackedValues()), null);
        });

        if (method_exists(static::class, 'restored')) {
            static::restored(fn ($model) => $model->writeHistory('restored', null, $model->historyState($model->trackedValues())));
        }
    }

    /**
     * The rows that go with this one when it is deleted or restored (the
     * SoftDeletesWithAudit cascade) are part of the same change: this row's
     * entry stands for them.
     */
    public function wrapSoftDeleteCascade(callable $cascade): void
    {
        TemplateHistory::muted($cascade);
    }

    /** The template this row belongs to. */
    public function historyTemplateId(): ?int
    {
        return $this->process_template_id;
    }

    /** What the entry calls this row: its name, label, title or file name. */
    public function historyLabel(bool $original = false): string
    {
        foreach (['label', 'title', 'name', 'caption', 'original_name'] as $field) {
            $value = $original ? $this->getOriginal($field) : $this->getAttribute($field);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * The step this row sits on, as it is named now.
     *
     * @return array{number: int, name: string}|null
     */
    public function historyStep(): ?array
    {
        if (! $this->template_step_id) {
            return null;
        }
        $step = \App\Models\TemplateStep::withTrashed()->find($this->template_step_id);

        return $step ? ['number' => (int) $step->step_number, 'name' => (string) $step->name] : null;
    }

    /** @return array<string, mixed> */
    private function trackedValues(): array
    {
        $values = [];
        foreach ($this->historyFields() as $field) {
            $value = $this->getAttribute($field);
            if ($value !== null && $value !== '' && $value !== []) {
                $values[$field] = $value;
            }
        }

        return $values;
    }

    /**
     * The fields, plus the names of the rows their ids point at as they are
     * now, so the entry still reads right after a rename or delete.
     *
     * @param  array<string, mixed>  $fields
     */
    private function historyState(array $fields, bool $original = false): array
    {
        $names = [];
        foreach ($fields as $field => $value) {
            if (TemplateHistory::isReference($field) && ($name = TemplateHistory::nameOf($field, $value)) !== null) {
                $names[$field] = $name;
            }
        }

        return array_filter([
            'label' => $this->historyLabel($original),
            'step' => $this->historyStep(),
            'fields' => $fields,
            'names' => $names,
        ], fn ($value, $key) => $key !== 'names' || $value !== [], ARRAY_FILTER_USE_BOTH);
    }

    private function writeHistory(string $event, ?array $before, ?array $after): void
    {
        $templateId = $this->historyTemplateId();
        if ($templateId) {
            TemplateHistory::record((int) $templateId, $this->historySubject().'.'.$event, $before, $after);
        }
    }
}
