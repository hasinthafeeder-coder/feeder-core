<?php

namespace Feeder\Core\Services\Courier\Performance;

use Feeder\Core\Enums\OrderStatus;

/**
 * Courier success-rate outcome rule shared by every portal.
 *
 * - DELIVERED orders are deliveries.
 * - RETURNED orders flagged after_hours and/or duplicate_warning_overridden are
 *   reseller-caused returns and are excluded from the success-rate denominator.
 * - Every other RETURNED order (damaged returns included) is a courier failure.
 * - All other statuses are not courier outcomes.
 *
 * Exclusion reads the persisted order flags, not orders.return_reason: legacy
 * returns have a null reason, and returns with both flags are stored as OTHER.
 * aggregateSelectSql() is the SQL form of classify() and must stay in step with it.
 */
final class CourierOutcomeClassification
{
    public const DELIVERED = 'DELIVERED';

    public const FAILED = 'FAILED';

    public const EXCLUDED_AFTER_HOURS = 'EXCLUDED_AFTER_HOURS';

    public const EXCLUDED_DUPLICATE = 'EXCLUDED_DUPLICATE';

    public const EXCLUDED_AFTER_HOURS_AND_DUPLICATE = 'EXCLUDED_AFTER_HOURS_AND_DUPLICATE';

    public const NOT_AN_OUTCOME = 'NOT_AN_OUTCOME';

    public static function classify(OrderStatus|string $status, bool $afterHours, bool $duplicateOverride): string
    {
        $status = $status instanceof OrderStatus ? $status : OrderStatus::tryFrom($status);

        if ($status === OrderStatus::DELIVERED) {
            return self::DELIVERED;
        }

        if ($status !== OrderStatus::RETURNED) {
            return self::NOT_AN_OUTCOME;
        }

        return match (true) {
            $afterHours && $duplicateOverride => self::EXCLUDED_AFTER_HOURS_AND_DUPLICATE,
            $afterHours => self::EXCLUDED_AFTER_HOURS,
            $duplicateOverride => self::EXCLUDED_DUPLICATE,
            default => self::FAILED,
        };
    }

    /**
     * @return list<string>
     */
    public static function outcomeStatusValues(): array
    {
        return [OrderStatus::DELIVERED->value, OrderStatus::RETURNED->value];
    }

    /**
     * Conditional-sum select list producing delivered_count, failed_count,
     * excluded_after_hours_count, excluded_duplicate_count and excluded_both_count.
     *
     * @return array{sql: string, bindings: list<string>}
     */
    public static function aggregateSelectSql(string $orderAlias): array
    {
        $status = $orderAlias.'.status';
        $afterHours = $orderAlias.'.after_hours';
        $duplicate = $orderAlias.'.duplicate_warning_overridden';
        $returned = OrderStatus::RETURNED->value;

        $sql = implode(', ', [
            "SUM(CASE WHEN {$status} = ? THEN 1 ELSE 0 END) AS delivered_count",
            "SUM(CASE WHEN {$status} = ? AND {$afterHours} = 0 AND {$duplicate} = 0 THEN 1 ELSE 0 END) AS failed_count",
            "SUM(CASE WHEN {$status} = ? AND {$afterHours} <> 0 AND {$duplicate} = 0 THEN 1 ELSE 0 END) AS excluded_after_hours_count",
            "SUM(CASE WHEN {$status} = ? AND {$afterHours} = 0 AND {$duplicate} <> 0 THEN 1 ELSE 0 END) AS excluded_duplicate_count",
            "SUM(CASE WHEN {$status} = ? AND {$afterHours} <> 0 AND {$duplicate} <> 0 THEN 1 ELSE 0 END) AS excluded_both_count",
        ]);

        return [
            'sql' => $sql,
            'bindings' => [OrderStatus::DELIVERED->value, $returned, $returned, $returned, $returned],
        ];
    }
}
