<?php

namespace App\Http\Requests\Web\Admin;

use App\Http\Requests\Concerns\ValidatesEquipmentParameters;
use App\Models\TemplateStep;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shared validation for adding/updating a process-template step. Route
 * middleware (role:Admin) gates access; the controller checks ownership.
 */
abstract class TemplateStepRequest extends FormRequest
{
    use ValidatesEquipmentParameters;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'kind' => ['nullable', Rule::in(TemplateStep::KINDS)],
            // Kind-specific configuration. Packing: what the station fills and how much fits.
            'config' => ['nullable', 'array'],
            'config.unit' => ['nullable', Rule::in(TemplateStep::PACKING_UNITS)],
            'config.carton_capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'config.pallet_capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'config.label_template_id' => ['nullable', 'integer', 'exists:label_templates,id'],
            // Same as the API: a typo must not switch the scale check on at 0 g.
            'config.unit_label' => ['nullable', 'boolean'],
            'config.weight_expected_g' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            'config.weight_tolerance_g' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'instruction' => 'nullable|string',
            'requires_confirmation' => 'boolean',
            'quantity_entry' => ['nullable', Rule::in(TemplateStep::QUANTITY_ENTRIES)],
            'estimated_duration_minutes' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:100000'],
            'setup_time_minutes' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:100000'],
            'run_time_per_unit_minutes' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:100000'],
            // Equipment key:value parameters (temperature, humidity, …) — a flat map.
            'parameters' => ['nullable', 'array', self::keyValueMapRule()],
            'parameters.*' => 'nullable|string|max:1000',
            'required_operators' => 'nullable|integer|min:1',
            'workstation_id' => 'nullable|exists:workstations,id',
            'workstation_type_id' => ['nullable', Rule::exists('workstation_types', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'process_segment_id' => 'nullable|exists:process_segments,id',
            'is_optional' => 'boolean',
            'variant_group' => 'nullable|string|max:50',
            'is_default_variant' => 'boolean',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $group = $this->input('variant_group');
            $isDefault = $this->boolean('is_default_variant');

            // A default flag only makes sense inside a variant group.
            if ($isDefault && blank($group)) {
                $v->errors()->add('is_default_variant', __('Mark a step as the default variant only when it belongs to a variant group.'));

                return;
            }

            // At most one default per (template, variant group).
            if ($isDefault && filled($group)) {
                $template = $this->route('process_template');
                $currentId = $this->route('step')?->id;

                $clash = TemplateStep::where('process_template_id', $template->id)
                    ->where('variant_group', $group)
                    ->where('is_default_variant', true)
                    ->when($currentId, fn ($q) => $q->where('id', '!=', $currentId))
                    ->exists();

                if ($clash) {
                    $v->errors()->add('is_default_variant', __('This variant group already has a default step.'));
                }
            }
        });
    }
}
