<?php

namespace App\Rules;

use App\Support\IsoWeek;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The week number exists in the year given with it or, without one, in a year
 * around today. Only some years have a week 53.
 */
class ExistingIsoWeek implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private readonly string $yearField) {}

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $year = data_get($this->data, $this->yearField);
        if (! is_numeric($value) || ($year && ! is_numeric($year))) {
            return; // The other rules say so.
        }

        if ($year && ! IsoWeek::exists((int) $year, (int) $value)) {
            $fail(__('There is no week :week in :year.', ['week' => $value, 'year' => $year]));
        } elseif (! $year && IsoWeek::nearestYear((int) $value, now()) === null) {
            $fail(__('There is no week :week around today. Enter its year.', ['week' => $value]));
        }
    }
}
