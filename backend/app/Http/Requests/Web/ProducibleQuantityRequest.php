<?php

namespace App\Http\Requests\Web;

use App\Models\WorkOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Asked by the new work order form, so it takes the same product type and BOMs
 * as creating the order and needs the same right.
 */
class ProducibleQuantityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', WorkOrder::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'product_type_id' => ['required', 'integer', Rule::exists('product_types', 'id')->whereNull('deleted_at')],
            'bom_template_ids' => ['nullable', 'array'],
            'bom_template_ids.*' => [
                'integer',
                Rule::exists('process_templates', 'id')
                    ->where('product_type_id', $this->input('product_type_id'))
                    ->whereNull('deleted_at'),
            ],
        ];
    }
}
