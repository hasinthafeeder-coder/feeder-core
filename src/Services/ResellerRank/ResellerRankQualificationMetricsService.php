<?php

namespace Feeder\Core\Services\ResellerRank;

use Feeder\Core\Models\Company;
use Feeder\Core\Support\ResellerRankCatalog;

/**
 * Qualification metrics for one reseller company.
 */
class ResellerRankQualificationMetricsService
{
    public function __construct(
        private readonly ResellerRankDeliveredOrderCounter $deliveredOrders,
        private readonly ResellerRankNetCashCalculator $netCash,
    ) {}

    /**
     * @return array{
     *     company_id: int,
     *     currency_code: string|null,
     *     qualifies_for_lkr_rank: bool,
     *     eligible_delivered_orders: int,
     *     payment_total: string,
     *     reversal_total: string,
     *     net_lkr_cash: string,
     *     candidate_rank_code: string|null,
     *     attribution_sources: list<string>,
     *     warnings: list<array{code: string, count: int, message: string}>,
     *     delivered: array<string, int>,
     *     cash: array<string, mixed>
     * }
     */
    public function metricsForCompany(Company $company): array
    {
        $company->loadMissing('operationMarket.currency');

        $currencyCode = $this->companyCurrencyCode($company);
        $warnings = [];
        $qualifies = $currencyCode === ResellerRankCatalog::QUALIFYING_CURRENCY;

        if ($company->operation_market_id === null) {
            $warnings[] = $this->warning('missing_market', 1, 'Company operation market is missing.');
        }

        if ($currencyCode === null) {
            $warnings[] = $this->warning('missing_currency', 1, 'Company operating currency could not be resolved.');
        } elseif ($currencyCode !== ResellerRankCatalog::QUALIFYING_CURRENCY) {
            $warnings[] = $this->warning(
                'non_lkr_currency',
                1,
                'Company operating currency is '.$currencyCode.' and is excluded from automatic LKR qualification.',
            );
        }

        $delivered = $this->deliveredOrders->countForCompany((int) $company->id);
        $cash = $this->netCash->calculateForCompany((int) $company->id);

        if ($delivered['mixed_currency_delivered_count'] > 0) {
            $warnings[] = $this->warning(
                'mixed_currency_orders',
                $delivered['mixed_currency_delivered_count'],
                'Delivered orders exist outside LKR and were excluded from the count.',
            );
        }

        if ($delivered['missing_remittance_count'] > 0) {
            $warnings[] = $this->warning(
                'missing_remittance_evidence',
                $delivered['missing_remittance_count'],
                'DELIVERED LKR orders without confirmed remittance evidence were excluded.',
            );
        }

        if ($delivered['inconsistent_evidence_count'] > 0) {
            $warnings[] = $this->warning(
                'inconsistent_remittance_evidence',
                $delivered['inconsistent_evidence_count'],
                'DELIVERED LKR orders with inconsistent shipment or tracking evidence were excluded.',
            );
        }

        if ($delivered['ambiguous_evidence_count'] > 0) {
            $warnings[] = $this->warning(
                'ambiguous_remittance_dates',
                $delivered['ambiguous_evidence_count'],
                'DELIVERED LKR orders with conflicting remittance business dates were excluded.',
            );
        }

        if ($cash['mixed_currency_payment_count'] > 0) {
            $warnings[] = $this->warning(
                'mixed_currency_payments',
                $cash['mixed_currency_payment_count'],
                'Non-LKR or currency-mismatched payment rows were excluded.',
            );
        }

        if ($cash['unresolved_attribution_count'] > 0) {
            $warnings[] = $this->warning(
                'unresolved_payment_attribution',
                $cash['unresolved_attribution_count'],
                'Payment rows with unreconstructable company attribution were excluded.',
            );
        }

        if ($cash['attribution_conflict_count'] > 0) {
            $warnings[] = $this->warning(
                'conflicting_payment_attribution',
                $cash['attribution_conflict_count'],
                'Payment rows with conflicting company or currency attribution were excluded.',
            );
        }

        if ($cash['invalid_reversal_count'] > 0) {
            $warnings[] = $this->warning(
                'invalid_reversal',
                $cash['invalid_reversal_count'],
                'Invalid, orphan, or mismatched reversal rows were excluded.',
            );
        }

        if ($cash['unknown_entry_type_count'] > 0) {
            $warnings[] = $this->warning(
                'unknown_entry_type',
                $cash['unknown_entry_type_count'],
                'Payment rows with unknown entry types were excluded.',
            );
        }

        if ($cash['ledger_amount_paid_mismatch']) {
            $warnings[] = $this->warning(
                'ledger_amount_paid_mismatch',
                1,
                'Ledger net LKR cash does not match invoice amount_paid totals.',
            );
        }

        $eligibleOrders = $qualifies ? $delivered['eligible_count'] : 0;
        $netCash = $qualifies ? $cash['net_cash'] : '0.00';
        $candidate = $qualifies
            ? ResellerRankCatalog::highestQualified($eligibleOrders, $netCash)
            : null;

        return [
            'company_id' => (int) $company->id,
            'currency_code' => $currencyCode,
            'qualifies_for_lkr_rank' => $qualifies,
            'eligible_delivered_orders' => $eligibleOrders,
            'payment_total' => $qualifies ? $cash['payment_total'] : '0.00',
            'reversal_total' => $qualifies ? $cash['reversal_total'] : '0.00',
            'net_lkr_cash' => $netCash,
            'candidate_rank_code' => $candidate['code'] ?? null,
            'attribution_sources' => $cash['attribution_sources'],
            'warnings' => $warnings,
            'delivered' => $delivered,
            'cash' => $cash,
        ];
    }

    private function companyCurrencyCode(Company $company): ?string
    {
        $code = $company->operationMarket?->currency?->iso_code
            ?? $company->operationMarket?->currency?->code
            ?? null;

        if ($code === null || trim((string) $code) === '') {
            return null;
        }

        return strtoupper(trim((string) $code));
    }

    /**
     * @return array{code: string, count: int, message: string}
     */
    private function warning(string $code, int $count, string $message): array
    {
        return [
            'code' => $code,
            'count' => $count,
            'message' => $message,
        ];
    }
}
