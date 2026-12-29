<?php

namespace Feeder\Core\Services\Courier\Performance;

use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\Order;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Courier delivery success metrics from persisted final order outcomes.
 *
 * Attribution: shipments.courier_id (one shipment per order, locked once booked).
 * Window: delivered_at for DELIVERED, returned_at for RETURNED.
 * Success rate: delivered / (delivered + failed); see CourierOutcomeClassification.
 * Ranking: Wilson 95% lower bound, only for samples of at least MINIMUM_SAMPLE.
 *
 * Cities are courier-scoped records, so city rows are only compared within one
 * courier. Cross-courier comparison uses district names normalized for case and
 * whitespace only; different spellings stay separate.
 */
class CourierPerformanceService
{
    public const MINIMUM_SAMPLE = 30;

    public const CONFIDENCE_PERCENT = 95;

    public const SAMPLE_SUFFICIENT = 'sufficient';

    public const SAMPLE_INSUFFICIENT = 'insufficient';

    /**
     * @return array{
     *     period: array<string, mixed>,
     *     couriers: list<array<string, mixed>>,
     *     totals: array<string, mixed>,
     *     diagnostics: array{undated_outcomes: int, unattributed_outcomes: int}
     * }
     */
    public function courierSummary(CourierPerformanceScope $scope): array
    {
        $aggregate = CourierOutcomeClassification::aggregateSelectSql('o');

        $rows = $this->attributedOutcomeQuery($scope)
            ->selectRaw('s.courier_id, '.$aggregate['sql'], $aggregate['bindings'])
            ->groupBy('s.courier_id')
            ->get();

        $couriers = $this->courierLabels($rows->pluck('courier_id')->all());

        $courierRows = [];
        $totals = $this->emptyCounts();

        foreach ($rows as $row) {
            $counts = $this->countsFrom($row);
            $totals = $this->addCounts($totals, $counts);
            $courierRows[] = $this->courierIdentity((int) $row->courier_id, $couriers) + $this->metricRow($counts);
        }

        return [
            'period' => $this->period($scope),
            'couriers' => $this->rank($courierRows),
            'totals' => $this->metricRow($totals),
            'diagnostics' => $this->diagnostics($scope),
        ];
    }

    /**
     * Courier rows grouped under each normalized district.
     *
     * @return array{
     *     period: array<string, mixed>,
     *     districts: list<array{key: string, label: string, source_names: list<string>, totals: array<string, mixed>, couriers: list<array<string, mixed>>}>
     * }
     */
    public function districtBreakdown(CourierPerformanceScope $scope): array
    {
        $aggregate = CourierOutcomeClassification::aggregateSelectSql('o');

        $rows = $this->attributedOutcomeQuery($scope)
            ->join('courier_cities as cc', 'cc.id', '=', 's.courier_city_id')
            ->selectRaw('s.courier_id, cc.district_name, '.$aggregate['sql'], $aggregate['bindings'])
            ->groupBy('s.courier_id', 'cc.district_name')
            ->get();

        $couriers = $this->courierLabels($rows->pluck('courier_id')->all());

        /** @var array<string, array{source_names: array<string, true>, couriers: array<int, array<string, int>>}> $districts */
        $districts = [];

        foreach ($rows as $row) {
            $key = self::normalizeDistrictKey($row->district_name);
            $courierId = (int) $row->courier_id;
            $districts[$key] ??= ['source_names' => [], 'couriers' => []];

            $rawName = trim((string) $row->district_name);
            if ($rawName !== '') {
                $districts[$key]['source_names'][$rawName] = true;
            }

            $districts[$key]['couriers'][$courierId] = $this->addCounts(
                $districts[$key]['couriers'][$courierId] ?? $this->emptyCounts(),
                $this->countsFrom($row),
            );
        }

        $result = [];

        foreach ($districts as $key => $district) {
            $courierRows = [];
            $totals = $this->emptyCounts();

            foreach ($district['couriers'] as $courierId => $counts) {
                $totals = $this->addCounts($totals, $counts);
                $courierRows[] = $this->courierIdentity($courierId, $couriers) + $this->metricRow($counts);
            }

            $sourceNames = array_keys($district['source_names']);
            sort($sourceNames);

            $result[] = [
                'key' => $key,
                'label' => $key === '' ? 'Unknown district' : mb_convert_case(mb_strtolower($key), MB_CASE_TITLE),
                'source_names' => $sourceNames,
                'totals' => $this->metricRow($totals),
                'couriers' => $this->rank($courierRows),
            ];
        }

        usort($result, static function (array $a, array $b): int {
            if ($a['key'] === '' || $b['key'] === '') {
                return $a['key'] === '' ? 1 : -1;
            }

            return strcmp($a['key'], $b['key']);
        });

        return [
            'period' => $this->period($scope),
            'districts' => $result,
        ];
    }

    /**
     * City rows for a single courier, keyed by courier_city_id.
     *
     * @return array{period: array<string, mixed>, courier: array<string, mixed>, cities: list<array<string, mixed>>}
     */
    public function cityBreakdownForCourier(CourierPerformanceScope $scope, int $courierId): array
    {
        $aggregate = CourierOutcomeClassification::aggregateSelectSql('o');

        $rows = $this->attributedOutcomeQuery($scope)
            ->where('s.courier_id', $courierId)
            ->selectRaw('s.courier_city_id, '.$aggregate['sql'], $aggregate['bindings'])
            ->groupBy('s.courier_city_id')
            ->get();

        $cities = CourierCity::query()
            ->whereIn('id', $rows->pluck('courier_city_id')->all())
            ->get(['id', 'city_name', 'name', 'district_name'])
            ->keyBy('id');

        $cityRows = [];

        foreach ($rows as $row) {
            $cityId = (int) $row->courier_city_id;
            $city = $cities->get($cityId);
            $cityName = trim((string) ($city?->city_name ?: $city?->name));

            $cityRows[] = [
                'courier_city_id' => $cityId,
                'label' => $cityName !== '' ? $cityName : 'City #'.$cityId,
                'district_name' => trim((string) ($city?->district_name ?? '')),
            ] + $this->metricRow($this->countsFrom($row));
        }

        return [
            'period' => $this->period($scope),
            'courier' => $this->courierIdentity($courierId, $this->courierLabels([$courierId])),
            'cities' => $this->rank($cityRows),
        ];
    }

    /**
     * Courier summary, district comparison and, when a courier is selected, its
     * city breakdown. The courier must have attributed outcomes within the scope.
     *
     * @return array{
     *     summary: array<string, mixed>,
     *     districts: list<array<string, mixed>>,
     *     courier_options: list<array{courier_id: int, courier_name: string, courier_code: string}>,
     *     selected_courier_id: int|null,
     *     city_breakdown: array<string, mixed>|null
     * }
     *
     * @throws ValidationException
     */
    public function report(CourierPerformanceScope $scope, ?int $courierId = null): array
    {
        $courierOptions = $this->couriersWithOutcomes($scope);
        $cityBreakdown = null;

        if ($courierId !== null) {
            if (! in_array($courierId, array_column($courierOptions, 'courier_id'), true)) {
                throw ValidationException::withMessages([
                    'courier_id' => ['The selected courier has no delivery outcomes in this scope and period.'],
                ]);
            }

            $cityBreakdown = $this->cityBreakdownForCourier($scope, $courierId);
        }

        return [
            'summary' => $this->courierSummary($scope),
            'districts' => $this->districtBreakdown($scope)['districts'],
            'courier_options' => $courierOptions,
            'selected_courier_id' => $courierId,
            'city_breakdown' => $cityBreakdown,
        ];
    }

    /**
     * Case- and whitespace-insensitive district key. Spelling variants are not merged.
     */
    public static function normalizeDistrictKey(?string $districtName): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim((string) $districtName)) ?? trim((string) $districtName);

        return mb_strtoupper($collapsed);
    }

    /**
     * Couriers with at least one attributed outcome in scope, for filter options.
     *
     * @return list<array{courier_id: int, courier_name: string, courier_code: string}>
     */
    public function couriersWithOutcomes(CourierPerformanceScope $scope): array
    {
        $ids = $this->attributedOutcomeQuery($scope)
            ->distinct()
            ->pluck('s.courier_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $labels = $this->courierLabels($ids);
        $result = array_map(fn (int $id): array => $this->courierIdentity($id, $labels), $ids);
        usort($result, static fn (array $a, array $b): int => strcasecmp($a['courier_name'], $b['courier_name']));

        return $result;
    }

    private function attributedOutcomeQuery(CourierPerformanceScope $scope): Builder
    {
        $query = $this->scopedOrderQuery($scope)
            ->join('shipments as s', 's.order_id', '=', 'o.id');

        return $this->applyOutcomeWindow($query, $scope);
    }

    /**
     * @return array{undated_outcomes: int, unattributed_outcomes: int}
     */
    private function diagnostics(CourierPerformanceScope $scope): array
    {
        $start = $scope->windowStart->toDateTimeString();
        $end = $scope->windowEnd->toDateTimeString();
        $delivered = OrderStatus::DELIVERED->value;
        $returned = OrderStatus::RETURNED->value;

        $row = $this->scopedOrderQuery($scope)
            ->leftJoin('shipments as s', 's.order_id', '=', 'o.id')
            ->whereIn('o.status', CourierOutcomeClassification::outcomeStatusValues())
            ->selectRaw(
                'SUM(CASE WHEN (o.status = ? AND o.delivered_at IS NULL) OR (o.status = ? AND o.returned_at IS NULL) THEN 1 ELSE 0 END) AS undated_outcomes, '
                .'SUM(CASE WHEN s.id IS NULL AND ((o.status = ? AND o.delivered_at BETWEEN ? AND ?) OR (o.status = ? AND o.returned_at BETWEEN ? AND ?)) THEN 1 ELSE 0 END) AS unattributed_outcomes',
                [$delivered, $returned, $delivered, $start, $end, $returned, $start, $end],
            )
            ->first();

        return [
            'undated_outcomes' => (int) ($row->undated_outcomes ?? 0),
            'unattributed_outcomes' => (int) ($row->unattributed_outcomes ?? 0),
        ];
    }

    private function scopedOrderQuery(CourierPerformanceScope $scope): Builder
    {
        $query = Order::query()
            ->toBase()
            ->from('orders', 'o')
            ->where('o.market_id', $scope->marketId);

        if ($scope->resellerCompanyId !== null) {
            $query->where('o.reseller_company_id', $scope->resellerCompanyId);
        }

        if ($scope->excludeTestOrders) {
            $query->where(static function (Builder $markers): void {
                $markers->whereNull('o.legacy_order_number')
                    ->orWhere(static function (Builder $unmarked): void {
                        foreach (CourierPerformanceScope::TEST_ORDER_MARKER_PREFIXES as $prefix) {
                            $unmarked->where('o.legacy_order_number', 'not like', $prefix.'%');
                        }
                    });
            });
        }

        return $query;
    }

    private function applyOutcomeWindow(Builder $query, CourierPerformanceScope $scope): Builder
    {
        $window = [$scope->windowStart->toDateTimeString(), $scope->windowEnd->toDateTimeString()];

        return $query->where(static function (Builder $outcome) use ($window): void {
            $outcome->where(static function (Builder $delivered) use ($window): void {
                $delivered->where('o.status', OrderStatus::DELIVERED->value)
                    ->whereBetween('o.delivered_at', $window);
            })->orWhere(static function (Builder $returned) use ($window): void {
                $returned->where('o.status', OrderStatus::RETURNED->value)
                    ->whereBetween('o.returned_at', $window);
            });
        });
    }

    /**
     * @param  array<string, int>  $counts
     * @return array<string, mixed>
     */
    private function metricRow(array $counts): array
    {
        $delivered = $counts['delivered'];
        $eligible = $delivered + $counts['failed'];
        $lowerBound = WilsonScoreInterval::lowerBound($delivered, $eligible);

        return [
            'delivered' => $delivered,
            'failed' => $counts['failed'],
            'eligible' => $eligible,
            'excluded' => [
                'after_hours' => $counts['excluded_after_hours'],
                'duplicate' => $counts['excluded_duplicate'],
                'after_hours_and_duplicate' => $counts['excluded_both'],
                'total' => $counts['excluded_after_hours'] + $counts['excluded_duplicate'] + $counts['excluded_both'],
            ],
            'success_rate' => $eligible > 0 ? round($delivered / $eligible * 100, 1) : null,
            'ranking_score' => $lowerBound !== null ? round($lowerBound * 100, 1) : null,
            'sample_status' => $eligible >= self::MINIMUM_SAMPLE ? self::SAMPLE_SUFFICIENT : self::SAMPLE_INSUFFICIENT,
            'rank' => null,
        ];
    }

    /**
     * Sufficient samples are ranked by Wilson lower bound; insufficient samples
     * follow, unranked, ordered by sample size.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function rank(array $rows): array
    {
        $label = static fn (array $row): string => (string) ($row['courier_name'] ?? $row['label'] ?? '');

        $sufficient = array_values(array_filter($rows, static fn (array $row): bool => $row['sample_status'] === self::SAMPLE_SUFFICIENT));
        $insufficient = array_values(array_filter($rows, static fn (array $row): bool => $row['sample_status'] !== self::SAMPLE_SUFFICIENT));

        usort($sufficient, static fn (array $a, array $b): int => [$b['ranking_score'], $b['eligible'], $label($a)] <=> [$a['ranking_score'], $a['eligible'], $label($b)]);
        usort($insufficient, static fn (array $a, array $b): int => [$b['eligible'], $label($a)] <=> [$a['eligible'], $label($b)]);

        foreach ($sufficient as $index => $row) {
            $sufficient[$index]['rank'] = $index + 1;
        }

        return [...$sufficient, ...$insufficient];
    }

    /**
     * @return array<string, int>
     */
    private function countsFrom(object $row): array
    {
        return [
            'delivered' => (int) ($row->delivered_count ?? 0),
            'failed' => (int) ($row->failed_count ?? 0),
            'excluded_after_hours' => (int) ($row->excluded_after_hours_count ?? 0),
            'excluded_duplicate' => (int) ($row->excluded_duplicate_count ?? 0),
            'excluded_both' => (int) ($row->excluded_both_count ?? 0),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function emptyCounts(): array
    {
        return [
            'delivered' => 0,
            'failed' => 0,
            'excluded_after_hours' => 0,
            'excluded_duplicate' => 0,
            'excluded_both' => 0,
        ];
    }

    /**
     * @param  array<string, int>  $a
     * @param  array<string, int>  $b
     * @return array<string, int>
     */
    private function addCounts(array $a, array $b): array
    {
        foreach ($b as $key => $value) {
            $a[$key] = ($a[$key] ?? 0) + $value;
        }

        return $a;
    }

    /**
     * @param  array<int|string, mixed>  $courierIds
     * @return \Illuminate\Support\Collection<int, Courier>
     */
    private function courierLabels(array $courierIds)
    {
        return Courier::withTrashed()
            ->whereIn('id', array_map('intval', $courierIds))
            ->get(['id', 'code', 'name'])
            ->keyBy('id');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Courier>  $couriers
     * @return array{courier_id: int, courier_name: string, courier_code: string}
     */
    private function courierIdentity(int $courierId, $couriers): array
    {
        $courier = $couriers->get($courierId);

        return [
            'courier_id' => $courierId,
            'courier_name' => (string) ($courier?->name ?? 'Courier #'.$courierId),
            'courier_code' => (string) ($courier?->code ?? ''),
        ];
    }

    /**
     * @return array{start: string, end: string, days: int, minimum_sample: int, confidence_percent: int}
     */
    private function period(CourierPerformanceScope $scope): array
    {
        return [
            'start' => $scope->windowStart->toIso8601String(),
            'end' => $scope->windowEnd->toIso8601String(),
            'days' => CourierPerformanceScope::WINDOW_DAYS,
            'minimum_sample' => self::MINIMUM_SAMPLE,
            'confidence_percent' => self::CONFIDENCE_PERCENT,
        ];
    }
}
