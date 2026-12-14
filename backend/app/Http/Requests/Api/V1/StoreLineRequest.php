<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // A cleared efficiency field means "no derating", not "no capacity".
        if ($this->exists('planning_efficiency_pct') && blank($this->input('planning_efficiency_pct'))) {
            $this->merge(['planning_efficiency_pct' => 100]);
        }

        // A cleared parallel-orders field means one order at a time.
        if ($this->exists('max_parallel_orders') && blank($this->input('max_parallel_orders'))) {
            $this->merge(['max_parallel_orders' => 1]);
        }
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:50', 'unique:lines,code'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            // divisions come with an optional module. Where it is absent the
            // table is not there to check against, and silently accepting an
            // id nothing can resolve is worse than refusing it — so the field
            // is prohibited rather than unvalidated.
            'division_id' => ['nullable', 'integer', \App\Models\Line::hasModuleRelation('division') ? 'exists:divisions,id' : 'prohibited'],
            'is_active' => ['nullable', 'boolean'],
            // Share of calendar capacity planning may load (100 = all of it).
            'planning_efficiency_pct' => ['nullable', 'numeric', 'min:1', 'max:100'],
            // Orders the line can run at once before the planner calls an overlap a conflict.
            'max_parallel_orders' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
