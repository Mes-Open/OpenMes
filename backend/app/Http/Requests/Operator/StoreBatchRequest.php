<?php

namespace App\Http\Requests\Operator;

use App\Rules\ManualLotAllowed;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Operator starts a batch on a work order. Route middleware gates the operator
 * area; the controller checks the order belongs to the selected line and runs
 * the plan check under the order lock.
 */
class StoreBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'work_order_id' => ['required', 'exists:work_orders,id'],
            'target_qty' => ['required', 'numeric', 'min:0.01'],
            'workstation_id' => ['nullable', 'exists:workstations,id'],
            'lot_number' => ['nullable', 'string', 'max:50', new ManualLotAllowed],
            'auto_lot' => ['nullable', 'boolean'],
        ];
    }
}
