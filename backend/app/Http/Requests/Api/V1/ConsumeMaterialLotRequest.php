<?php

namespace App\Http\Requests\Api\V1;

use App\Models\BatchStep;
use App\Models\MaterialLot;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Booking a lot onto a batch step (`POST /api/v1/material-lots/{lot}/consume`).
 *
 * The caller must be allowed to see the work order the step belongs to, as
 * when recording consumption against an allocation: an operator books
 * material on the orders of their own lines, not on another line's — and an
 * account without a role books none.
 */
class ConsumeMaterialLotRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null || $user->getRoleNames()->isEmpty()) {
            return false;
        }

        // An unknown step is a validation error, answered by rules() below.
        $step = BatchStep::with('batch.workOrder')->find($this->integer('batch_step_id'));
        if ($step === null) {
            return true;
        }

        // A soft-deleted batch hides the order; nobody books onto that.
        $workOrder = $step->batch?->workOrder;

        return $workOrder !== null && $user->can('view', $workOrder);
    }

    public function rules(): array
    {
        $lot = $this->route('materialLot');

        return [
            'batch_step_id' => ['required', 'integer', 'exists:batch_steps,id'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'sublot_id' => ['nullable', 'integer', Rule::exists('material_sublots', 'id')
                ->where('parent_lot_id', $lot instanceof MaterialLot ? $lot->id : 0)],
        ];
    }
}
