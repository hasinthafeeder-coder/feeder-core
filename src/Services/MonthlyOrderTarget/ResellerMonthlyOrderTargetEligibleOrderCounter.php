<?php

namespace Feeder\Core\Services\MonthlyOrderTarget;

use Carbon\CarbonInterface;
use Feeder\Core\Enums\CourierReceiptImportRowMatchResult;
use Feeder\Core\Enums\CourierReceiptImportStatus;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\CourierReceiptImport;
use Feeder\Core\Models\CourierReceiptImportRow;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Support\Collection;

/**
 * Counts courier-confirmed DELIVERED orders for a reseller company/market/month.
 *
 * Authoritative evidence matches IntroducerBonusQualifyingOrderCollector /
 * ResellerEarningEligibilityEvaluator: status DELIVERED plus a confirmed
 * MATCHED remittance row whose shipment links are consistent. Manual DELIVERED
 * alone is never enough. Duplicate remittance rows never inflate the count
 * (orders are counted once). Ambiguous or inconsistent evidence is excluded.
 */
class ResellerMonthlyOrderTargetEligibleOrderCounter
{
    public function __construct(
        private readonly MarketBusinessDateResolver $businessDates,
    ) {}

    public function countForCompany(
        int $resellerCompanyId,
        Market $market,
        int $year,
        int $month,
    ): int {
        return count($this->collectForCompany($resellerCompanyId, $market, $year, $month));
    }

    /**
     * @return list<int> Distinct eligible order ids
     */
    public function collectForCompany(
        int $resellerCompanyId,
        Market $market,
        int $year,
        int $month,
    ): array {
        if ($resellerCompanyId < 1) {
            return [];
        }

        $orders = Order::query()
            ->where('reseller_company_id', $resellerCompanyId)
            ->where('market_id', $market->id)
            ->where('status', OrderStatus::DELIVERED->value)
            ->get(['id', 'market_id']);

        if ($orders->isEmpty()) {
            return [];
        }

        $rows = $this->confirmedMatchedRows($orders->pluck('id')->map(fn ($id) => (int) $id)->all());
        $rowsByOrder = $rows->groupBy(fn (CourierReceiptImportRow $row): int => (int) $row->matched_order_id);
        $shipments = $this->shipmentsFor($rows);

        $eligible = [];

        foreach ($rowsByOrder as $orderId => $orderRows) {
            $order = $orders->firstWhere('id', (int) $orderId);

            if (! $order instanceof Order) {
                continue;
            }

            if ($this->orderQualifies($market, $order, $orderRows, $shipments, $year, $month)) {
                $eligible[] = (int) $order->id;
            }
        }

        sort($eligible);

        return $eligible;
    }

    /**
     * @param  list<int>  $orderIds
     * @return Collection<int, CourierReceiptImportRow>
     */
    private function confirmedMatchedRows(array $orderIds): Collection
    {
        $rows = collect();

        foreach (array_chunk($orderIds, 500) as $chunk) {
            $chunkRows = CourierReceiptImportRow::query()
                ->with('import')
                ->whereIn('matched_order_id', $chunk)
                ->where('match_result', CourierReceiptImportRowMatchResult::MATCHED->value)
                ->whereHas('import', function ($query): void {
                    $query->where('status', CourierReceiptImportStatus::CONFIRMED->value)
                        ->whereNotNull('confirmed_at');
                })
                ->orderBy('id')
                ->get();

            $rows = $rows->concat($chunkRows);
        }

        return $rows->sortBy('id')->values();
    }

    /**
     * @param  Collection<int, CourierReceiptImportRow>  $rows
     * @return Collection<int, Shipment>
     */
    private function shipmentsFor(Collection $rows): Collection
    {
        $shipmentIds = $rows
            ->pluck('matched_shipment_id')
            ->filter(fn ($id): bool => (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($shipmentIds === []) {
            return collect();
        }

        $shipments = collect();

        foreach (array_chunk($shipmentIds, 500) as $chunk) {
            $shipments = $shipments->concat(
                Shipment::query()->whereIn('id', $chunk)->get()
            );
        }

        return $shipments->keyBy('id');
    }

    /**
     * @param  Collection<int, CourierReceiptImportRow>  $orderRows
     * @param  Collection<int, Shipment>  $shipments
     */
    private function orderQualifies(
        Market $market,
        Order $order,
        Collection $orderRows,
        Collection $shipments,
        int $year,
        int $month,
    ): bool {
        $consistentDates = [];

        foreach ($orderRows as $row) {
            $import = $row->import;

            if (! $import instanceof CourierReceiptImport || $import->confirmed_at === null) {
                continue;
            }

            $businessDate = $this->businessDate($market, $import->confirmed_at);
            $shipment = $shipments->get((int) $row->matched_shipment_id);

            if (
                ! $shipment instanceof Shipment
                || ! $this->linksAreConsistent($row, $order, $shipment, (int) $import->courier_service_id)
            ) {
                continue;
            }

            $consistentDates[] = $businessDate;
        }

        if ($consistentDates === []) {
            return false;
        }

        $uniqueDates = array_values(array_unique($consistentDates));

        // Ambiguous multi-date evidence is excluded (not credited, not fatal).
        if (count($uniqueDates) > 1) {
            return false;
        }

        return $this->inMonth($uniqueDates[0], $year, $month);
    }

    private function linksAreConsistent(
        CourierReceiptImportRow $row,
        Order $order,
        Shipment $shipment,
        int $importCourierServiceId,
    ): bool {
        if ((int) $row->matched_order_id !== (int) $order->id) {
            return false;
        }

        if ((int) $row->matched_shipment_id !== (int) $shipment->id) {
            return false;
        }

        if ((int) $shipment->order_id !== (int) $order->id) {
            return false;
        }

        if ($importCourierServiceId < 1 || (int) $shipment->courier_service_id !== $importCourierServiceId) {
            return false;
        }

        $tracking = trim((string) ($row->normalized_tracking_number ?? ''));

        return $tracking !== '' && trim((string) $shipment->tracking_number) === $tracking;
    }

    private function businessDate(Market $market, CarbonInterface $confirmedAt): string
    {
        return $this->businessDates->businessDateString($market, $confirmedAt);
    }

    private function inMonth(string $businessDate, int $year, int $month): bool
    {
        return str_starts_with($businessDate, sprintf('%04d-%02d-', $year, $month));
    }
}
