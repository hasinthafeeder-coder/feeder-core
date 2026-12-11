<?php

namespace Feeder\Core\Services\MonthlyOrderTarget;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Market;
use Feeder\Core\Support\MarketBusinessDateResolver;

/**
 * Grace: three complete months from the company's original registration timestamp.
 *
 * Registration date is companies.created_at and is never mutated by this feature.
 * A calendar month is enforceable only when its market-local start is on or after
 * the grace end instant (registration + 3 months, no overflow).
 */
class ResellerMonthlyOrderTargetGracePeriod
{
    public const COMPLETE_MONTHS = 3;

    public function __construct(
        private readonly MarketBusinessDateResolver $businessDates,
    ) {}

    public function registrationAt(Company $company): CarbonImmutable
    {
        return CarbonImmutable::parse($company->created_at)->utc();
    }

    public function graceEndsAt(Company $company): CarbonImmutable
    {
        return $this->registrationAt($company)->addMonthsNoOverflow(self::COMPLETE_MONTHS);
    }

    public function isPeriodEnforceable(
        Company $company,
        Market $market,
        int $year,
        int $month,
    ): bool {
        $periodStart = $this->periodStart($market, $year, $month);

        return $periodStart->greaterThanOrEqualTo($this->graceEndsAt($company));
    }

    public function periodStart(Market $market, int $year, int $month): CarbonImmutable
    {
        $timezone = $this->businessDates->timezoneFor($market);

        return CarbonImmutable::create($year, $month, 1, 0, 0, 0, $timezone);
    }

    public function previousCompletedPeriod(
        Market $market,
        ?CarbonInterface $at = null,
    ): array {
        $timezone = $this->businessDates->timezoneFor($market);
        $local = ($at === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::instance($at)->utc()
        )->timezone($timezone);

        $previous = $local->startOfMonth()->subMonthNoOverflow();

        return [
            'year' => (int) $previous->year,
            'month' => (int) $previous->month,
            'timezone' => $timezone,
        ];
    }
}
