<?php

namespace Feeder\Core\Services\ResellerRank;

use Carbon\CarbonInterface;
use Feeder\Core\Enums\CourierReceiptImportRowMatchResult;
use Feeder\Core\Enums\CourierReceiptImportStatus;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Market;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Feeder\Core\Support\ResellerRankCatalog;
use Illuminate\Support\Facades\DB;

/**
 * Counts distinct courier-confirmed DELIVERED LKR orders for one reseller company.
 *
 * Evidence matches ResellerMonthlyOrderTargetEligibleOrderCounter /
 * ResellerEarningEligibilityEvaluator: DELIVERED plus confirmed MATCHED remittance
 * with consistent shipment links. DELIVERED alone is never enough.
 */
class ResellerRankDeliveredOrderCounter
{
    private const CHUNK_SIZE = 500;

    public function __construct(
        private readonly MarketBusinessDateResolver $businessDates,
    ) {}

    /**
     * @return array{
     *     eligible_count: int,
     *     delivered_lkr_count: int,
     *     missing_remittance_count: int,
     *     inconsistent_evidence_count: int,
     *     ambiguous_evidence_count: int,
     *     mixed_currency_delivered_count: int
     * }
     */
    public function countForCompany(int $resellerCompanyId): array
    {
        $empty = [
            'eligible_count' => 0,
            'delivered_lkr_count' => 0,
            'missing_remittance_count' => 0,
            'inconsistent_evidence_count' => 0,
            'ambiguous_evidence_count' => 0,
            'mixed_currency_delivered_count' => 0,
        ];

        if ($resellerCompanyId < 1) {
            return $empty;
        }

        $mixedCurrencyCount = (int) DB::table('orders')
            ->where('reseller_company_id', $resellerCompanyId)
            ->where('status', OrderStatus::DELIVERED->value)
            ->where(function ($query): void {
                $query->whereNull('currency_code_snapshot')
                    ->orWhere('currency_code_snapshot', '!=', ResellerRankCatalog::QUALIFYING_CURRENCY);
            })
            ->count();

        $eligibleCount = 0;
        $deliveredLkrCount = 0;
        $missingCount = 0;
        $inconsistentCount = 0;
        $ambiguousCount = 0;

        DB::table('orders')
            ->where('reseller_company_id', $resellerCompanyId)
            ->where('status', OrderStatus::DELIVERED->value)
            ->where('currency_code_snapshot', ResellerRankCatalog::QUALIFYING_CURRENCY)
            ->orderBy('id')
            ->select(['id', 'market_id'])
            ->chunkById(self::CHUNK_SIZE, function ($orders) use (
                &$eligibleCount,
                &$deliveredLkrCount,
                &$missingCount,
                &$inconsistentCount,
                &$ambiguousCount,
            ): void {
                $orderIds = [];
                $marketIds = [];

                foreach ($orders as $order) {
                    $orderIds[] = (int) $order->id;
                    if ($order->market_id !== null) {
                        $marketIds[(int) $order->market_id] = (int) $order->market_id;
                    }
                }

                $deliveredLkrCount += count($orderIds);
                $markets = $this->marketsById(array_values($marketIds));
                $evidenceByOrder = $this->evidenceByOrder($orderIds);
                $shipments = $this->shipmentsForEvidence($evidenceByOrder);

                foreach ($orders as $order) {
                    $orderId = (int) $order->id;
                    $rows = $evidenceByOrder[$orderId] ?? [];

                    if ($rows === []) {
                        $missingCount++;
                        continue;
                    }

                    $market = $markets[(int) $order->market_id] ?? null;
                    $classification = $this->classifyOrderEvidence($orderId, $rows, $shipments, $market);

                    if ($classification === 'eligible') {
                        $eligibleCount++;
                        continue;
                    }

                    if ($classification === 'ambiguous') {
                        $ambiguousCount++;
                        continue;
                    }

                    $inconsistentCount++;
                }
            });

        return [
            'eligible_count' => $eligibleCount,
            'delivered_lkr_count' => $deliveredLkrCount,
            'missing_remittance_count' => $missingCount,
            'inconsistent_evidence_count' => $inconsistentCount,
            'ambiguous_evidence_count' => $ambiguousCount,
            'mixed_currency_delivered_count' => $mixedCurrencyCount,
        ];
    }

    /**
     * @param  list<int>  $marketIds
     * @return array<int, Market>
     */
    private function marketsById(array $marketIds): array
    {
        if ($marketIds === []) {
            return [];
        }

        return Market::query()
            ->whereIn('id', $marketIds)
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * @param  list<int>  $orderIds
     * @return array<int, list<object>>
     */
    private function evidenceByOrder(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $rows = DB::table('courier_receipt_import_rows as rows')
            ->join('courier_receipt_imports as imports', 'imports.id', '=', 'rows.courier_receipt_import_id')
            ->whereIn('rows.matched_order_id', $orderIds)
            ->where('rows.match_result', CourierReceiptImportRowMatchResult::MATCHED->value)
            ->where('imports.status', CourierReceiptImportStatus::CONFIRMED->value)
            ->whereNotNull('imports.confirmed_at')
            ->orderBy('rows.id')
            ->get([
                'rows.id',
                'rows.matched_order_id',
                'rows.matched_shipment_id',
                'rows.normalized_tracking_number',
                'imports.courier_service_id',
                'imports.confirmed_at',
            ]);

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(int) $row->matched_order_id][] = $row;
        }

        return $grouped;
    }

    /**
     * @param  array<int, list<object>>  $evidenceByOrder
     * @return array<int, object>
     */
    private function shipmentsForEvidence(array $evidenceByOrder): array
    {
        $shipmentIds = [];

        foreach ($evidenceByOrder as $rows) {
            foreach ($rows as $row) {
                $shipmentId = (int) ($row->matched_shipment_id ?? 0);
                if ($shipmentId > 0) {
                    $shipmentIds[$shipmentId] = $shipmentId;
                }
            }
        }

        if ($shipmentIds === []) {
            return [];
        }

        $shipments = [];

        foreach (array_chunk(array_values($shipmentIds), self::CHUNK_SIZE) as $chunk) {
            $rows = DB::table('shipments')
                ->whereIn('id', $chunk)
                ->get(['id', 'order_id', 'courier_service_id', 'tracking_number']);

            foreach ($rows as $row) {
                $shipments[(int) $row->id] = $row;
            }
        }

        return $shipments;
    }

    /**
     * @param  list<object>  $rows
     * @param  array<int, object>  $shipments
     */
    private function classifyOrderEvidence(int $orderId, array $rows, array $shipments, ?Market $market): string
    {
        $consistentDates = [];
        $sawConsistent = false;

        foreach ($rows as $row) {
            $shipment = $shipments[(int) ($row->matched_shipment_id ?? 0)] ?? null;

            if (! $this->linksAreConsistent($row, $orderId, $shipment)) {
                continue;
            }

            $sawConsistent = true;
            $confirmedAt = $row->confirmed_at;

            if ($market instanceof Market && $confirmedAt !== null) {
                $consistentDates[] = $this->businessDates->businessDateString(
                    $market,
                    $confirmedAt instanceof CarbonInterface
                        ? $confirmedAt
                        : \Carbon\CarbonImmutable::parse((string) $confirmedAt),
                );
            } else {
                $consistentDates[] = substr((string) $confirmedAt, 0, 10);
            }
        }

        if (! $sawConsistent) {
            return 'inconsistent';
        }

        $uniqueDates = array_values(array_unique($consistentDates));

        if (count($uniqueDates) > 1) {
            return 'ambiguous';
        }

        return 'eligible';
    }

    private function linksAreConsistent(object $row, int $orderId, ?object $shipment): bool
    {
        if ($shipment === null) {
            return false;
        }

        if ((int) $row->matched_order_id !== $orderId) {
            return false;
        }

        if ((int) $row->matched_shipment_id !== (int) $shipment->id) {
            return false;
        }

        if ((int) $shipment->order_id !== $orderId) {
            return false;
        }

        $importCourierServiceId = (int) ($row->courier_service_id ?? 0);
        if ($importCourierServiceId < 1 || (int) $shipment->courier_service_id !== $importCourierServiceId) {
            return false;
        }

        $tracking = trim((string) ($row->normalized_tracking_number ?? ''));

        return $tracking !== '' && trim((string) $shipment->tracking_number) === $tracking;
    }
}
