<?php

namespace Feeder\Core\Tests\Unit\Courier;

use Feeder\Core\Services\Courier\Performance\WilsonScoreInterval;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class WilsonScoreIntervalTest extends TestCase
{
    public function test_zero_trials_has_no_bound(): void
    {
        $this->assertNull(WilsonScoreInterval::lowerBound(0, 0));
    }

    public function test_perfect_small_samples_are_pulled_down_hard(): void
    {
        // For p = 1 the bound reduces to n / (n + z^2).
        $z2 = WilsonScoreInterval::Z_95 ** 2;

        $this->assertEqualsWithDelta(1 / (1 + $z2), WilsonScoreInterval::lowerBound(1, 1), 1e-12);
        $this->assertEqualsWithDelta(3 / (3 + $z2), WilsonScoreInterval::lowerBound(3, 3), 1e-12);
        $this->assertEqualsWithDelta(0.4385, WilsonScoreInterval::lowerBound(3, 3), 0.0001);
        $this->assertEqualsWithDelta(0.8865, WilsonScoreInterval::lowerBound(30, 30), 0.0001);
    }

    public function test_zero_successes_has_zero_lower_bound(): void
    {
        $this->assertSame(0.0, WilsonScoreInterval::lowerBound(0, 50));
    }

    public function test_known_reference_values(): void
    {
        $this->assertEqualsWithDelta(0.9104, WilsonScoreInterval::lowerBound(190, 200), 0.0001);
        $this->assertEqualsWithDelta(0.4038, WilsonScoreInterval::lowerBound(50, 100), 0.0001);
    }

    public function test_large_sample_ranks_above_tiny_perfect_sample(): void
    {
        $this->assertGreaterThan(
            WilsonScoreInterval::lowerBound(30, 30),
            WilsonScoreInterval::lowerBound(190, 200),
        );
        $this->assertGreaterThan(
            WilsonScoreInterval::lowerBound(3, 3),
            WilsonScoreInterval::lowerBound(27, 30),
        );
    }

    public function test_bound_is_never_above_the_observed_rate(): void
    {
        foreach ([[1, 2], [7, 10], [29, 30], [999, 1000]] as [$successes, $trials]) {
            $bound = WilsonScoreInterval::lowerBound($successes, $trials);

            $this->assertGreaterThanOrEqual(0.0, $bound);
            $this->assertLessThan($successes / $trials, $bound);
        }
    }

    public function test_invalid_inputs_are_rejected(): void
    {
        foreach ([[-1, 5], [6, 5], [1, -1]] as [$successes, $trials]) {
            try {
                WilsonScoreInterval::lowerBound($successes, $trials);
                $this->fail('Expected an exception for '.$successes.'/'.$trials);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        WilsonScoreInterval::lowerBound(1, 2, 0.0);
    }
}
