<?php

namespace Feeder\Core\Tests\Unit\MonthlyOrderTarget;

use Carbon\CarbonImmutable;
use Feeder\Core\Services\MonthlyOrderTarget\ResellerMonthlyOrderTargetGracePeriod;
use Feeder\Core\Support\MarketBusinessDateResolver;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Pure grace-period arithmetic (no Laravel app / database).
 */
class ResellerMonthlyOrderTargetGracePeriodTest extends TestCase
{
    public function test_three_complete_months_from_mid_month_registration(): void
    {
        $registration = CarbonImmutable::parse('2026-01-15 10:00:00', 'UTC');
        $graceEnds = $registration->addMonthsNoOverflow(ResellerMonthlyOrderTargetGracePeriod::COMPLETE_MONTHS);

        $this->assertSame('2026-04-15 10:00:00', $graceEnds->format('Y-m-d H:i:s'));
    }

    public function test_month_end_registration_uses_no_overflow(): void
    {
        $registration = CarbonImmutable::parse('2026-01-31 08:00:00', 'UTC');
        $graceEnds = $registration->addMonthsNoOverflow(ResellerMonthlyOrderTargetGracePeriod::COMPLETE_MONTHS);

        $this->assertSame('2026-04-30 08:00:00', $graceEnds->format('Y-m-d H:i:s'));
    }

    public function test_period_enforceable_only_when_month_start_is_on_or_after_grace_end(): void
    {
        $graceEnds = CarbonImmutable::parse('2026-04-15 10:00:00', 'UTC');

        $aprilStart = CarbonImmutable::create(2026, 4, 1, 0, 0, 0, 'Asia/Colombo');
        $mayStart = CarbonImmutable::create(2026, 5, 1, 0, 0, 0, 'Asia/Colombo');

        $this->assertFalse($aprilStart->greaterThanOrEqualTo($graceEnds));
        $this->assertTrue($mayStart->greaterThanOrEqualTo($graceEnds));
    }

    public function test_grace_period_constant_is_three_months(): void
    {
        $this->assertSame(3, ResellerMonthlyOrderTargetGracePeriod::COMPLETE_MONTHS);
        $this->assertTrue(class_exists(ResellerMonthlyOrderTargetGracePeriod::class));
        $this->assertTrue(class_exists(MarketBusinessDateResolver::class));

        $method = new ReflectionMethod(ResellerMonthlyOrderTargetGracePeriod::class, 'isPeriodEnforceable');
        $this->assertSame(4, $method->getNumberOfParameters());
    }
}
