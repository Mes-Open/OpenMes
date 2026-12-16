<?php

namespace App\Support;

/**
 * Arithmetic on time spans given as [start, end] unix seconds — used to count
 * line time lost to stops without counting an hour twice when two stops of
 * the same line overlap.
 */
final class TimeSpans
{
    /**
     * Sorted, non-overlapping union of spans.
     *
     * @param  array<int, array{0: int, 1: int}>  $spans
     * @return array<int, array{0: int, 1: int}>
     */
    public static function merge(array $spans): array
    {
        usort($spans, fn (array $a, array $b) => $a[0] <=> $b[0]);

        $merged = [];
        foreach ($spans as [$start, $end]) {
            $last = array_key_last($merged);
            if ($last !== null && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }

    /** @param  array<int, array{0: int, 1: int}>  $spans  merged */
    public static function length(array $spans): int
    {
        return array_sum(array_map(fn (array $s) => $s[1] - $s[0], $spans));
    }

    /**
     * Seconds two merged span lists have in common.
     *
     * @param  array<int, array{0: int, 1: int}>  $a
     * @param  array<int, array{0: int, 1: int}>  $b
     */
    public static function overlap(array $a, array $b): int
    {
        $total = 0;
        $i = $j = 0;
        while ($i < count($a) && $j < count($b)) {
            $total += max(0, min($a[$i][1], $b[$j][1]) - max($a[$i][0], $b[$j][0]));
            $a[$i][1] < $b[$j][1] ? $i++ : $j++;
        }

        return $total;
    }
}
