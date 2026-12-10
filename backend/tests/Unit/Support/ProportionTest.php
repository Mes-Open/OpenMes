<?php

namespace Tests\Unit\Support;

use App\Support\Proportion;
use PHPUnit\Framework\TestCase;

class ProportionTest extends TestCase
{
    public function test_it_shares_out_everything_in_proportion(): void
    {
        $this->assertSame([1 => 2.0, 2 => 6.0], Proportion::split(8, [1 => 1.0, 2 => 3.0]));

        // Thirds cannot be exact; the sum still is.
        $shares = Proportion::split(10, ['a' => 1.0, 'b' => 1.0, 'c' => 1.0], decimals: 3);
        $this->assertEqualsWithDelta(10, array_sum($shares), 1e-9);
        $this->assertEqualsWithDelta(3.333, $shares['c'], 0.0011);
    }

    public function test_caps_move_the_rest_to_those_with_room_and_nobody_goes_over(): void
    {
        $this->assertSame(['a' => 1.0, 'b' => 5.0], Proportion::split(6, ['a' => 1.0, 'b' => 1.0], ['a' => 1.0, 'b' => 9.0]));
        $this->assertSame(['a' => 1.0, 'b' => 2.0], Proportion::split(6, ['a' => 1.0, 'b' => 1.0], ['a' => 1.0, 'b' => 2.0]));
        $this->assertSame(['a' => 0.0, 'b' => 4.0], Proportion::split(4, ['a' => 0.0, 'b' => 6.0], ['a' => 0.0, 'b' => 6.0]));
    }

    public function test_nothing_to_share_or_nobody_to_share_it_with_is_nothing(): void
    {
        $this->assertSame(['a' => 0.0], Proportion::split(0, ['a' => 1.0]));
        $this->assertSame(['a' => 0.0], Proportion::split(5, ['a' => 0.0]));
        $this->assertSame([], Proportion::split(5, []));
    }
}
