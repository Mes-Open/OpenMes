<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The packaging lots an operator picked before packing starts: per material, one or more lots with quantities. */
class StartPackingStepRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route is behind auth + role:Operator|Supervisor|Admin middleware.
    }

    public function rules(): array
    {
        return [
            'picks' => ['nullable', 'array'],
            'picks.*' => ['array'],
            'picks.*.*.material_lot_id' => ['required', 'integer', 'exists:material_lots,id'],
            // A user kept from the recipe (#344) chooses lots only and the server fills
            // them; one who reads it states each quantity. A quantity sent
            // from someone kept from the recipe would let them probe the required amount ("must sum to …").
            'picks.*.*.picked_qty' => \App\Support\RecipeVisibility::canSee() ? ['required', 'numeric', 'gt:0'] : ['prohibited'],
        ];
    }
}
