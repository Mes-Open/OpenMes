<?php

namespace App\Rules;

use App\Services\Lot\BatchLotRules;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A LOT typed by hand is refused while the install takes every LOT from the
 * LOT sequence (Settings -> System -> Production Rules). An empty value is
 * left to the sequence and always passes.
 */
class ManualLotAllowed implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '' || BatchLotRules::manualEntryAllowed()) {
            return;
        }

        $fail(__('A LOT cannot be typed by hand: LOT numbers come from the LOT sequence (Settings -> System -> Production Rules).'));
    }
}
