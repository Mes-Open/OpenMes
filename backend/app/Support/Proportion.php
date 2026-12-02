<?php

namespace App\Support;

/** Shares a quantity out, so that rounding never loses or adds any of it. */
final class Proportion
{
    /**
     * In proportion to the weights, up to each cap. What rounding and the caps
     * leave over goes to those with room, in order. Anything beyond all the caps
     * together is not shared out.
     *
     * @param  array<int|string, float>  $weights
     * @param  array<int|string, float>|null  $caps  same keys; null for no limit
     * @return array<int|string, float>
     */
    public static function split(float $total, array $weights, ?array $caps = null, int $decimals = 4): array
    {
        $sum = array_sum($weights);
        $shares = array_fill_keys(array_keys($weights), 0.0);

        if ($total <= 0 || $sum <= 0) {
            return $shares;
        }

        $left = $total;
        foreach ($weights as $key => $weight) {
            $shares[$key] = max(0.0, min(round($total * $weight / $sum, $decimals), $left, $caps[$key] ?? INF));
            $left = round($left - $shares[$key], $decimals);
        }

        foreach (array_keys(array_filter($weights, fn (float $weight) => $weight > 0)) as $key) {
            $extra = max(0.0, min($left, ($caps[$key] ?? INF) - $shares[$key]));
            $shares[$key] = round($shares[$key] + $extra, $decimals);
            $left = round($left - $extra, $decimals);
        }

        return $shares;
    }
}
