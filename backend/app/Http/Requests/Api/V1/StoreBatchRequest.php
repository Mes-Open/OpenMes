<?php

namespace App\Http\Requests\Api\V1;

use App\Models\WorkOrder;
use App\Rules\ManualLotAllowed;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Create a batch for a work order over the API. The plan check (closed order,
 * overproduction, whole pieces) runs in the controller under the order lock.
 */
class StoreBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', WorkOrder::class);
    }

    public function rules(): array
    {
        return [
            'target_qty' => ['required', 'numeric', 'min:0.01'],
            'workstation_id' => ['nullable', 'exists:workstations,id'],
            'lot_number' => ['nullable', 'string', 'max:50', new ManualLotAllowed],
        ];
    }
}
