<?php

namespace Feeder\Core\Services\ResellerRank;

use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Models\Company;
use Feeder\Core\Support\ResellerRankCatalog;

/**
 * Read-only historical rank dry-run. Never writes rank, award, payment, or order rows.
 */
class ResellerRankDryRunService
{
    public function __construct(
        private readonly ResellerRankQualificationMetricsService $metrics,
    ) {}

    /**
     * @return array{
     *     generated_at: string,
     *     timezone: string,
     *     company_count: int,
     *     lkr_company_count: int,
     *     excluded_company_count: int,
     *     warning_company_count: int,
     *     companies: list<array<string, mixed>>
     * }
     */
    public function report(?int $companyId = null): array
    {
        $query = Company::query()
            ->with(['operationMarket.currency', 'portal'])
            ->whereHas('portal', static function ($portal): void {
                $portal->where('code', PortalCode::RESELLER->value);
            })
            ->orderBy('id');

        if ($companyId !== null && $companyId > 0) {
            $query->whereKey($companyId);
        }

        $companies = [];
        $lkrCount = 0;
        $excludedCount = 0;
        $warningCount = 0;

        $query->chunkById(50, function ($chunk) use (&$companies, &$lkrCount, &$excludedCount, &$warningCount): void {
            foreach ($chunk as $company) {
                $row = $this->rowForCompany($company);
                $companies[] = $row;

                if ($row['qualifies_for_lkr_rank']) {
                    $lkrCount++;
                } else {
                    $excludedCount++;
                }

                if ($row['warnings'] !== []) {
                    $warningCount++;
                }
            }
        });

        return [
            'generated_at' => now(ResellerRankCatalog::TIMEZONE)->toIso8601String(),
            'timezone' => ResellerRankCatalog::TIMEZONE,
            'company_count' => count($companies),
            'lkr_company_count' => $lkrCount,
            'excluded_company_count' => $excludedCount,
            'warning_company_count' => $warningCount,
            'companies' => $companies,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rowForCompany(Company $company): array
    {
        $metrics = $this->metrics->metricsForCompany($company);

        return [
            'company_id' => $metrics['company_id'],
            'currency_code' => $metrics['currency_code'],
            'qualifies_for_lkr_rank' => $metrics['qualifies_for_lkr_rank'],
            'eligible_delivered_orders' => $metrics['eligible_delivered_orders'],
            'payment_total' => $metrics['payment_total'],
            'reversal_total' => $metrics['reversal_total'],
            'net_lkr_cash' => $metrics['net_lkr_cash'],
            'candidate_rank_code' => $metrics['candidate_rank_code'],
            'attribution_sources' => $metrics['attribution_sources'],
            'warnings' => $metrics['warnings'],
            'excluded' => [
                'missing_remittance_evidence' => $metrics['delivered']['missing_remittance_count'],
                'inconsistent_remittance_evidence' => $metrics['delivered']['inconsistent_evidence_count'],
                'ambiguous_remittance_dates' => $metrics['delivered']['ambiguous_evidence_count'],
                'mixed_currency_orders' => $metrics['delivered']['mixed_currency_delivered_count'],
                'excluded_payments' => $metrics['cash']['excluded_payment_count'],
                'invalid_reversals' => $metrics['cash']['invalid_reversal_count'],
                'unknown_entry_types' => $metrics['cash']['unknown_entry_type_count'],
                'unresolved_attribution' => $metrics['cash']['unresolved_attribution_count'],
                'conflicting_attribution' => $metrics['cash']['attribution_conflict_count'],
                'mixed_currency_payments' => $metrics['cash']['mixed_currency_payment_count'],
            ],
            'invoice_amount_paid_total' => $metrics['cash']['invoice_amount_paid_total'],
            'ledger_amount_paid_mismatch' => $metrics['cash']['ledger_amount_paid_mismatch'],
        ];
    }
}
