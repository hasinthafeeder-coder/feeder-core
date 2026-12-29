<?php

namespace Feeder\Core\Services\Courier\Performance;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Server-resolved scope for courier performance metrics.
 *
 * Build it only from authorized context (actor company, validated market),
 * never directly from request input.
 */
final class CourierPerformanceScope
{
    public const WINDOW_DAYS = 180;

    /**
     * legacy_order_number prefixes written by admin load-test and settlement
     * test-data generators. Matched with LIKE 'prefix%', which is
     * case-insensitive under the database's *_ci collation.
     *
     * @var list<string>
     */
    public const TEST_ORDER_MARKER_PREFIXES = [
        'LOADTEST:',
        'SETTLETEST:',
        'MANSETTLE',
        'COURIERTEST',
    ];

    private function __construct(
        public readonly int $marketId,
        public readonly ?int $resellerCompanyId,
        public readonly bool $excludeTestOrders,
        public readonly CarbonImmutable $windowStart,
        public readonly CarbonImmutable $windowEnd,
    ) {}

    public static function forResellerCompany(int $resellerCompanyId, int $marketId, ?CarbonImmutable $now = null): self
    {
        if ($resellerCompanyId <= 0) {
            throw new InvalidArgumentException('A reseller company is required.');
        }

        return self::make($marketId, $resellerCompanyId, false, $now);
    }

    /**
     * All resellers in one market. Test-generated orders are always excluded.
     */
    public static function acrossResellers(int $marketId, ?CarbonImmutable $now = null): self
    {
        return self::make($marketId, null, true, $now);
    }

    private static function make(int $marketId, ?int $resellerCompanyId, bool $excludeTestOrders, ?CarbonImmutable $now): self
    {
        if ($marketId <= 0) {
            throw new InvalidArgumentException('A market is required.');
        }

        $end = $now ?? CarbonImmutable::now();

        return new self(
            $marketId,
            $resellerCompanyId,
            $excludeTestOrders,
            $end->subDays(self::WINDOW_DAYS),
            $end,
        );
    }
}
