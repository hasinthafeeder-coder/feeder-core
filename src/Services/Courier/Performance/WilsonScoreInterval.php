<?php

namespace Feeder\Core\Services\Courier\Performance;

use InvalidArgumentException;

/**
 * Wilson score interval for a binomial proportion.
 *
 * The lower bound is a conservative success-rate estimate: small samples are
 * pulled towards zero, so 3/3 never outranks 190/200.
 */
final class WilsonScoreInterval
{
    /**
     * Two-sided 95% confidence.
     */
    public const Z_95 = 1.959963984540054;

    /**
     * @return float|null Fraction in [0, 1], or null when there are no trials.
     */
    public static function lowerBound(int $successes, int $trials, float $z = self::Z_95): ?float
    {
        if ($trials < 0 || $successes < 0 || $successes > $trials) {
            throw new InvalidArgumentException('Successes must be between 0 and the number of trials.');
        }

        if ($z <= 0) {
            throw new InvalidArgumentException('The z-score must be positive.');
        }

        if ($trials === 0) {
            return null;
        }

        if ($successes === 0) {
            return 0.0;
        }

        $n = (float) $trials;
        $p = $successes / $n;
        $z2 = $z * $z;

        $centre = $p + $z2 / (2 * $n);
        $margin = $z * sqrt(($p * (1 - $p) + $z2 / (4 * $n)) / $n);
        $lower = ($centre - $margin) / (1 + $z2 / $n);

        return max(0.0, min(1.0, $lower));
    }
}
