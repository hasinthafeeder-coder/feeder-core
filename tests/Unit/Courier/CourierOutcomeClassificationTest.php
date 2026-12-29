<?php

namespace Feeder\Core\Tests\Unit\Courier;

use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Services\Courier\Performance\CourierOutcomeClassification;
use Feeder\Core\Services\Courier\Performance\CourierPerformanceScope;
use Feeder\Core\Services\Courier\Performance\CourierPerformanceService;
use PHPUnit\Framework\TestCase;

class CourierOutcomeClassificationTest extends TestCase
{
    public function test_delivered_is_a_delivery_regardless_of_flags(): void
    {
        foreach ([[false, false], [true, false], [false, true], [true, true]] as [$afterHours, $duplicate]) {
            $this->assertSame(
                CourierOutcomeClassification::DELIVERED,
                CourierOutcomeClassification::classify(OrderStatus::DELIVERED, $afterHours, $duplicate),
            );
        }
    }

    public function test_returned_without_flags_is_a_courier_failure(): void
    {
        $this->assertSame(
            CourierOutcomeClassification::FAILED,
            CourierOutcomeClassification::classify(OrderStatus::RETURNED, false, false),
        );
        $this->assertSame(
            CourierOutcomeClassification::FAILED,
            CourierOutcomeClassification::classify('RETURNED', false, false),
        );
    }

    public function test_reseller_flags_exclude_returns_independently_and_together(): void
    {
        $this->assertSame(
            CourierOutcomeClassification::EXCLUDED_AFTER_HOURS,
            CourierOutcomeClassification::classify(OrderStatus::RETURNED, true, false),
        );
        $this->assertSame(
            CourierOutcomeClassification::EXCLUDED_DUPLICATE,
            CourierOutcomeClassification::classify(OrderStatus::RETURNED, false, true),
        );
        $this->assertSame(
            CourierOutcomeClassification::EXCLUDED_AFTER_HOURS_AND_DUPLICATE,
            CourierOutcomeClassification::classify(OrderStatus::RETURNED, true, true),
        );
    }

    public function test_non_terminal_and_unknown_statuses_are_not_outcomes(): void
    {
        $statuses = [
            OrderStatus::PENDING,
            OrderStatus::FIRST_ATTEMPT,
            OrderStatus::SECOND_ATTEMPT,
            OrderStatus::THIRD_ATTEMPT,
            OrderStatus::HOLD,
            OrderStatus::CONFIRMED,
            OrderStatus::PRINT,
            OrderStatus::PRINTED,
            OrderStatus::PACKING,
            OrderStatus::DISPATCHED,
            OrderStatus::CANCELLED,
        ];

        foreach ($statuses as $status) {
            $this->assertSame(
                CourierOutcomeClassification::NOT_AN_OUTCOME,
                CourierOutcomeClassification::classify($status, false, false),
                $status->value,
            );
        }

        $this->assertSame(
            CourierOutcomeClassification::NOT_AN_OUTCOME,
            CourierOutcomeClassification::classify('SOMETHING_ELSE', false, false),
        );
    }

    public function test_aggregate_sql_covers_every_bucket_with_matching_bindings(): void
    {
        $aggregate = CourierOutcomeClassification::aggregateSelectSql('o');

        foreach (['delivered_count', 'failed_count', 'excluded_after_hours_count', 'excluded_duplicate_count', 'excluded_both_count'] as $alias) {
            $this->assertStringContainsString('AS '.$alias, $aggregate['sql']);
        }

        $this->assertSame(substr_count($aggregate['sql'], '?'), count($aggregate['bindings']));
        $this->assertSame(['DELIVERED', 'RETURNED', 'RETURNED', 'RETURNED', 'RETURNED'], $aggregate['bindings']);
        $this->assertStringNotContainsString('return_reason', $aggregate['sql']);
    }

    public function test_district_keys_normalize_only_case_and_whitespace(): void
    {
        $this->assertSame('NUWARA ELIYA', CourierPerformanceService::normalizeDistrictKey("  Nuwara \t Eliya "));
        $this->assertSame('NUWARA ELIYA', CourierPerformanceService::normalizeDistrictKey('NUWARA ELIYA'));
        $this->assertSame('MONARAGALA', CourierPerformanceService::normalizeDistrictKey('Monaragala'));
        $this->assertSame('MONERAGALA', CourierPerformanceService::normalizeDistrictKey('Moneragala'));
        $this->assertSame('', CourierPerformanceService::normalizeDistrictKey(null));
    }

    public function test_scope_uses_a_180_day_window_and_admin_test_markers(): void
    {
        $now = \Carbon\CarbonImmutable::parse('2026-12-25 10:00:00');

        $reseller = CourierPerformanceScope::forResellerCompany(5, 1, $now);
        $this->assertSame(5, $reseller->resellerCompanyId);
        $this->assertFalse($reseller->excludeTestOrders);
        $this->assertSame('2026-06-28 10:00:00', $reseller->windowStart->toDateTimeString());
        $this->assertSame('2026-12-25 10:00:00', $reseller->windowEnd->toDateTimeString());

        $global = CourierPerformanceScope::acrossResellers(1, $now);
        $this->assertNull($global->resellerCompanyId);
        $this->assertTrue($global->excludeTestOrders);
        $this->assertSame(
            ['LOADTEST:', 'SETTLETEST:', 'MANSETTLE', 'COURIERTEST'],
            CourierPerformanceScope::TEST_ORDER_MARKER_PREFIXES,
        );

        $this->expectException(\InvalidArgumentException::class);
        CourierPerformanceScope::forResellerCompany(0, 1, $now);
    }
}
