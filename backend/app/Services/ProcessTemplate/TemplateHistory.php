<?php

namespace App\Services\ProcessTemplate;

use App\Models\AuditLog;
use App\Models\Material;
use App\Models\ProcessSegment;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\TemplateStep;
use App\Models\Workstation;
use App\Models\WorkstationType;

/**
 * The change history of a process template: audit-log entries written against
 * the template for every change to it or to the rows it is made of (steps and
 * their checklist items, outputs, media and photos, BOM lines). Written by
 * RecordsTemplateHistory from model events, so web, API and import edits all
 * land here; read by TemplateHistoryPresenter for the template page.
 *
 * Entry state: ['label' => string, 'step' => ?['number' => int, 'name' => string],
 * 'fields' => [field => value]] — on an update only the changed fields.
 */
class TemplateHistory
{
    private static int $muted = 0;

    /** Write one entry, unless recording is muted. The user is the signed-in one by default. */
    public static function record(int $templateId, string $action, ?array $before, ?array $after, ?int $userId = null): void
    {
        if (self::$muted > 0) {
            return;
        }

        AuditLog::create([
            'user_id' => $userId ?? auth()->id(),
            'entity_type' => ProcessTemplate::class,
            'entity_id' => $templateId,
            'action' => $action,
            'before_state' => $before,
            'after_state' => $after,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Run $fn without recording: a bulk write (copying a whole template) that is
     * described by one entry of its own instead of one per row.
     */
    public static function muted(callable $fn): mixed
    {
        self::$muted++;
        try {
            return $fn();
        } finally {
            self::$muted--;
        }
    }

    /**
     * The steps were put in a new order. One entry for the whole move, with the
     * order before and after as [step_number => name].
     *
     * @param  array<int, string>  $before
     * @param  array<int, string>  $after
     */
    public static function recordReorder(ProcessTemplate $template, array $before, array $after): void
    {
        if ($before === $after) {
            return;
        }
        self::record($template->id, 'template_steps.reordered', $before, $after);
    }

    /** Fields that hold the id of another row, shown by that row's name. */
    private const REFERENCES = [
        'workstation_id' => Workstation::class,
        'workstation_type_id' => WorkstationType::class,
        'process_segment_id' => ProcessSegment::class,
        'material_id' => Material::class,
        'product_type_id' => ProductType::class,
        'template_step_id' => TemplateStep::class,
    ];

    public static function isReference(string $field): bool
    {
        return isset(self::REFERENCES[$field]);
    }

    /** The name of the row an id field points at, deleted rows included. */
    public static function nameOf(string $field, mixed $id): ?string
    {
        $model = self::REFERENCES[$field] ?? null;
        if ($model === null || $id === null || $id === '') {
            return null;
        }
        $row = $model::withTrashed()->find($id);
        if ($row === null) {
            return null;
        }

        return $row instanceof TemplateStep ? "{$row->step_number}. {$row->name}" : (string) $row->name;
    }

    /** @return array<int, string> */
    public static function stepOrder(ProcessTemplate $template): array
    {
        return $template->steps()->orderBy('step_number')->pluck('name', 'step_number')->all();
    }
}
