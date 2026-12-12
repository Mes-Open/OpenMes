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
        $week = filter_var($value, FILTER_VALIDATE_INT);
        $year = data_get($this->data, $this->yearField);
        $given = $year !== null && $year !== '';
        $year = filter_var($year, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 9999]]);
        if ($week === false || ($given && $year === false)) {
            return; // The fields' own rules say what is wrong.
        }

        if ($given && ! IsoWeek::exists($year, $week)) {
            $fail(__('There is no week :week in :year.', ['week' => $week, 'year' => $year]));
        } elseif (! $given && IsoWeek::nearestYear($week, now()) === null) {
            $fail(__('There is no week :week around today. Enter its year.', ['week' => $week]));
        }
    }
}
