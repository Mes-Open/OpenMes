<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // A cleared parallel-orders field means one order at a time, as on create
        // and in the web form. An omitted field leaves the line unchanged.
        if ($this->exists('max_parallel_orders') && blank($this->input('max_parallel_orders'))) {
            $this->merge(['max_parallel_orders' => 1]);
        }
    }

    public function rules(): array
    {
        $lineId = $this->route('line')?->id;

        return [
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('lines', 'code')->ignore($lineId)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            // divisions come with an optional module. Where it is absent the
            // table is not there to check against, and silently accepting an
            // id nothing can resolve is worse than refusing it — so the field
            // is prohibited rather than unvalidated.
            'division_id' => ['sometimes', 'nullable', 'integer', \App\Models\Line::hasModuleRelation('division') ? 'exists:divisions,id' : 'prohibited'],
            'is_active' => ['sometimes', 'boolean'],
            // Share of calendar capacity planning may load (100 = all of it).
            'planning_efficiency_pct' => ['sometimes', 'required', 'numeric', 'min:1', 'max:100'],
            // Orders the line can run at once before the planner calls an overlap a conflict.
            'max_parallel_orders' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
        ];
    }
}
