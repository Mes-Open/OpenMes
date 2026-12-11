<?php

namespace App\Exceptions;

use App\Models\Material;
use Exception;

class InsufficientStockException extends Exception
{
    public function __construct(
        public readonly Material $material,
        public readonly float $required,
        public readonly float $available,
    ) {
        // The required quantity is the recipe's: a user kept from it (#344) is
        // told what is short, not by how much.
        if (! \App\Support\RecipeVisibility::canSee()) {
            parent::__construct(__('Not enough stock of ":name" (:code) for this step.', [
                'name' => $material->name,
                'code' => $material->code,
            ]));

            return;
        }

        parent::__construct(__(
            'Insufficient stock for material ":name" (:code): required :required :unit, available :available :unit.',
            [
                'name' => $material->name,
                'code' => $material->code,
                'required' => number_format($required, 4),
                'unit' => $material->unit_of_measure,
                'available' => number_format($available, 4),
            ]
        ));
    }
}
