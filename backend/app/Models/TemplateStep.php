<?php

namespace App\Models;

use App\Models\Concerns\KeepsRecordedExecution;
use App\Models\Concerns\PropagatesTemplateChanges;
use App\Models\Concerns\RecordsTemplateHistory;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TemplateStep extends Model
{
    /**
     * What kind of work the step is. Production is the default and what every
     * step was until packing became a step of its own: one that the packing
     * station executes, with its configuration (unit / carton / pallet, how many
     * per box, which label) instead of one behaviour for the whole plant.
     */
    public const KIND_PRODUCTION = 'production';

    public const KIND_PACKING = 'packing';

    public const KINDS = [self::KIND_PRODUCTION, self::KIND_PACKING];

    /**
     * How the operator logs the pieces leaving the running step (transfer
     * flow): good / scrap counts typed in, with a small +1 beside them, or one
     * large +1 per good piece and one per scrapped piece.
     */
    public const QUANTITY_ENTRY_QUANTITIES = 'quantities';

    public const QUANTITY_ENTRY_PIECE = 'piece';

    public const QUANTITY_ENTRIES = [self::QUANTITY_ENTRY_QUANTITIES, self::QUANTITY_ENTRY_PIECE];

    /** Packing container levels, innermost first. */
    public const PACKING_UNITS = ['unit', 'carton', 'pallet'];

    /**
     * A packing step's config as stored: only the keys the step declares, numbers
     * as numbers (forms post strings), the container level defaulting to a carton.
     * Shared by the web and API step requests so both write the same shape.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function normalisePackingConfig(array $config): array
    {
        $int = fn ($v) => ($v === null || $v === '') ? null : (int) $v;
        $num = fn ($v) => ($v === null || $v === '') ? null : round((float) $v, 2);
        $out = [
            'unit' => in_array($config['unit'] ?? null, self::PACKING_UNITS, true) ? $config['unit'] : 'carton',
            'carton_capacity' => $int($config['carton_capacity'] ?? null),
            'pallet_capacity' => $int($config['pallet_capacity'] ?? null),
            'label_template_id' => $int($config['label_template_id'] ?? null),
            // Print a label for every unit scanned here (a box label read off the
            // unit's serial). On by default; off, the label shows only for a unit
            // that has none yet. Stored only when switched off.
            'unit_label' => isset($config['unit_label']) && ! filter_var($config['unit_label'], FILTER_VALIDATE_BOOLEAN) ? false : null,
            // Weight check: each unit is weighed before it goes into the box; set
            // the expected weight to switch it on, the tolerance says how far off
            // it may be (grams).
            'weight_expected_g' => $num($config['weight_expected_g'] ?? null),
            'weight_tolerance_g' => isset($config['weight_expected_g']) && $config['weight_expected_g'] !== '' ? ($num($config['weight_tolerance_g'] ?? null) ?? 0.0) : null,
        ];

        return array_filter($out, fn ($v) => $v !== null);
    }

    use HasFactory;
    use KeepsRecordedExecution;
    use PropagatesTemplateChanges;
    use RecordsTemplateHistory;
    use SoftDeletesWithAudit;

    public $timestamps = false;

    protected $fillable = [
        'process_template_id',
        'process_segment_id',
        'step_number',
        'name',
        'kind',
        'config',
        'instruction',
        'estimated_duration_minutes',
        'required_operators',
        'min_duration_minutes',
        'requires_confirmation',
        'quantity_entry',
        'workstation_id',
        'workstation_type_id',
        'setup_time_minutes',
        'run_time_per_unit_minutes',
        'parameters',
        'is_optional',
        'variant_group',
        'is_default_variant',
    ];

    protected function casts(): array
    {
        return [
            'step_number' => 'integer',
            'estimated_duration_minutes' => 'integer',
            'setup_time_minutes' => 'integer',
            'run_time_per_unit_minutes' => 'decimal:2',
            'parameters' => 'array',
            'config' => 'array',
            'required_operators' => 'integer',
            'min_duration_minutes' => 'integer',
            'requires_confirmation' => 'boolean',
            'is_optional' => 'boolean',
            'is_default_variant' => 'boolean',
        ];
    }

    /**
     * Get the process template that owns this step.
     */
    public function processTemplate(): BelongsTo
    {
        return $this->belongsTo(ProcessTemplate::class);
    }

    /**
     * Get the workstation for this step.
     */
    public function workstation(): BelongsTo
    {
        return $this->belongsTo(Workstation::class);
    }

    /**
     * Optional Process Segment (ISA-95) this step references for its defaults.
     */
    public function processSegment(): BelongsTo
    {
        return $this->belongsTo(ProcessSegment::class);
    }

    /**
     * ISA-95 Equipment Class required for this step (#52). A specific machine is
     * assigned to the batch step at dispatch; null means any workstation.
     */
    public function workstationType(): BelongsTo
    {
        return $this->belongsTo(WorkstationType::class);
    }

    /**
     * Reference photo(s) attached to this specific step. Currently one per step.
     */
    public function photos(): HasMany
    {
        return $this->hasMany(ProcessTemplatePhoto::class);
    }

    /** Rich work-instruction media (images, PDFs, videos) for this step. */
    public function media(): HasMany
    {
        return $this->hasMany(TemplateStepMedia::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Checklist items defined on this step. */
    public function checklistItems(): HasMany
    {
        return $this->hasMany(TemplateStepChecklistItem::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Typed operator-output definitions on this step. */
    public function outputs(): HasMany
    {
        return $this->hasMany(TemplateStepOutput::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Soft-deleting a step cascades to its rich-instruction media, checklist items and outputs. */
    public function softDeleteCascades(): array
    {
        return [
            [TemplateStepMedia::class, 'template_step_id'],
            [TemplateStepChecklistItem::class, 'template_step_id'],
            [TemplateStepOutput::class, 'template_step_id'],
        ];
    }

    /**
     * Resolve the effective instruction — the step's own value overrides, but if
     * empty we fall back to the linked Process Segment's standard instruction.
     */
    public function effectiveInstruction(): ?string
    {
        return $this->instruction ?? $this->processSegment?->standard_instruction;
    }

    /**
     * Resolve the effective estimated duration — step value wins; otherwise
     * fall back to the linked Process Segment's default.
     */
    public function effectiveDuration(): ?int
    {
        return $this->estimated_duration_minutes ?? $this->processSegment?->estimated_duration_minutes;
    }

    /**
     * Resolve the effective operator requirement — step value wins; otherwise
     * fall back to the linked Process Segment's default; otherwise one operator.
     */
    public function effectiveRequiredOperators(): int
    {
        // Treat a missing OR zero step value as "unset" so it defers to the
        // segment default, then to one operator (validation enforces min:1, but
        // factories/imports/direct writes could store 0).
        return ($this->required_operators ?: null)
            ?? $this->processSegment?->required_operators
            ?? 1;
    }

    /**
     * Skills an operator must hold to run this step. Steps have no skill list
     * of their own; it comes from the linked Process Segment, and an unlinked
     * step requires none — which leaves scheduling unconstrained by skills.
     *
     * @return list<int>
     */
    public function effectiveRequiredSkillIds(): array
    {
        return array_values(array_unique(array_map('intval', array_filter(
            (array) ($this->processSegment?->required_skill_ids ?? []),
            fn ($id) => is_numeric($id),
        ))));
    }

    /**
     * Resolve the effective ISA-95 Equipment Class — the step's own value wins;
     * otherwise fall back to the linked Process Segment's workstation type (#52).
     */
    public function effectiveWorkstationType(): ?int
    {
        return $this->workstation_type_id ?? $this->processSegment?->workstation_type_id;
    }

    /**
     * Resolve the effective equipment parameters — the linked Process Segment
     * supplies defaults, the step's own values override them key by key. Both
     * absent yields an empty map. Used by the work-order snapshot so a client can
     * read the recipe an external system needs to drive equipment.
     *
     * @return array<string, mixed>
     */
    public function effectiveParameters(): array
    {
        return array_merge(
            $this->processSegment?->parameters ?? [],
            $this->parameters ?? [],
        );
    }

    protected function recordedExecutionScope(): array
    {
        return [
            'checklist' => TemplateStepChecklistItem::query()->where('template_step_id', $this->id),
            'outputs' => TemplateStepOutput::query()->where('template_step_id', $this->id),
        ];
    }

    public function historySubject(): string
    {
        return 'template_step';
    }

    /** The fields whose changes go into the template's change history. */
    public function historyFields(): array
    {
        return [
            'name',
            'instruction',
            'workstation_id',
            'workstation_type_id',
            'process_segment_id',
            'estimated_duration_minutes',
            'setup_time_minutes',
            'run_time_per_unit_minutes',
            'required_operators',
            'min_duration_minutes',
            'requires_confirmation',
            'quantity_entry',
            'is_optional',
            'kind',
        ];
    }

    /** A step is its own step context: number and name as they are now. */
    public function historyStep(): ?array
    {
        return ['number' => (int) $this->step_number, 'name' => (string) $this->name];
    }
}
