<?php

namespace Feeder\Core\Support;

/**
 * Authoritative reseller-company rank catalog.
 *
 * Rank codes are stable. Thresholds are cumulative lifetime values.
 * Qualification requires BOTH delivered-order count and net LKR cash.
 */
final class ResellerRankCatalog
{
    public const QUALIFYING_CURRENCY = 'LKR';

    public const TIMEZONE = 'Asia/Colombo';

    /**
     * @return list<array{
     *     code: string,
     *     name: string,
     *     incremental_orders: int,
     *     cumulative_orders: int,
     *     cumulative_net_cash: string,
     *     badge: string,
     *     badge_idle: string
     * }>
     */
    public static function ranks(): array
    {
        return [
            self::rank('stone', 'Stone', 5000, 5000, '1000000.00'),
            self::rank('bronze', 'Bronze', 10000, 15000, '7500000.00'),
            self::rank('silver', 'Silver', 15000, 30000, '15000000.00'),
            self::rank('gold', 'Gold', 20000, 50000, '25000000.00'),
            self::rank('sapphire', 'Sapphire', 25000, 75000, '37500000.00'),
            self::rank('ruby', 'Ruby', 30000, 105000, '55000000.00'),
            self::rank('emerald', 'Emerald', 35000, 140000, '70000000.00'),
            self::rank('diamond', 'Diamond', 40000, 180000, '90000000.00'),
            self::rank('black-diamond', 'Black Diamond', 45000, 225000, '120000000.00'),
            self::rank('imperial-diamond', 'Imperial Diamond', 50000, 275000, '150000000.00'),
        ];
    }

    /**
     * @return array<string, array{
     *     code: string,
     *     name: string,
     *     incremental_orders: int,
     *     cumulative_orders: int,
     *     cumulative_net_cash: string,
     *     badge: string,
     *     badge_idle: string
     * }>
     */
    public static function keyedByCode(): array
    {
        $keyed = [];

        foreach (self::ranks() as $rank) {
            $keyed[$rank['code']] = $rank;
        }

        return $keyed;
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_column(self::ranks(), 'code');
    }

    /**
     * @return array{
     *     code: string,
     *     name: string,
     *     incremental_orders: int,
     *     cumulative_orders: int,
     *     cumulative_net_cash: string,
     *     badge: string,
     *     badge_idle: string
     * }|null
     */
    public static function find(?string $code): ?array
    {
        if ($code === null || $code === '') {
            return null;
        }

        return self::keyedByCode()[strtolower(trim($code))] ?? null;
    }

    public static function indexOf(?string $code): int
    {
        if ($code === null || $code === '') {
            return -1;
        }

        $index = array_search(strtolower(trim($code)), self::codes(), true);

        return $index === false ? -1 : (int) $index;
    }

    public static function isHigher(?string $candidate, ?string $current): bool
    {
        return self::indexOf($candidate) > self::indexOf($current);
    }

    /**
     * Highest rank whose BOTH cumulative thresholds are met.
     *
     * @return array{
     *     code: string,
     *     name: string,
     *     incremental_orders: int,
     *     cumulative_orders: int,
     *     cumulative_net_cash: string,
     *     badge: string,
     *     badge_idle: string
     * }|null
     */
    public static function highestQualified(int $eligibleDeliveredOrders, string $netLkrCash): ?array
    {
        $normalizedCash = self::normalizeCash($netLkrCash);
        $qualified = null;

        foreach (self::ranks() as $rank) {
            $meetsOrders = $eligibleDeliveredOrders >= $rank['cumulative_orders'];
            $meetsCash = bccomp($normalizedCash, $rank['cumulative_net_cash'], 2) >= 0;

            if ($meetsOrders && $meetsCash) {
                $qualified = $rank;
            }
        }

        return $qualified;
    }

    /**
     * @return array{
     *     code: string,
     *     name: string,
     *     incremental_orders: int,
     *     cumulative_orders: int,
     *     cumulative_net_cash: string,
     *     badge: string,
     *     badge_idle: string
     * }|null
     */
    public static function nextAfter(?string $currentCode): ?array
    {
        $ranks = self::ranks();
        $index = self::indexOf($currentCode);

        if ($index < 0) {
            return $ranks[0] ?? null;
        }

        return $ranks[$index + 1] ?? null;
    }

    public static function normalizeCash(string $amount): string
    {
        $trimmed = trim($amount);

        if ($trimmed === '' || ! is_numeric($trimmed)) {
            return '0.00';
        }

        return bcadd($trimmed, '0', 2);
    }

    /**
     * @return array{
     *     code: string,
     *     name: string,
     *     incremental_orders: int,
     *     cumulative_orders: int,
     *     cumulative_net_cash: string,
     *     badge: string,
     *     badge_idle: string
     * }
     */
    private static function rank(
        string $code,
        string $name,
        int $incrementalOrders,
        int $cumulativeOrders,
        string $cumulativeNetCash,
    ): array {
        return [
            'code' => $code,
            'name' => $name,
            'incremental_orders' => $incrementalOrders,
            'cumulative_orders' => $cumulativeOrders,
            'cumulative_net_cash' => $cumulativeNetCash,
            'badge' => 'unlocked/'.$code.'.gif',
            'badge_idle' => 'idle/'.$code.'.gif',
        ];
    }
}
