<?php

namespace Feeder\Core\Services\ResellerRank;

use Feeder\Core\Models\Company;
use Feeder\Core\Models\ResellerCompanyRank;
use Feeder\Core\Models\ResellerCompanyRankAward;
use Feeder\Core\Models\User;
use Feeder\Core\Support\ResellerRankCatalog;
use Illuminate\Support\Facades\Schema;

class ResellerRankDashboardPayloadService
{
    public function __construct(
        private readonly ResellerRankAccessService $access,
        private readonly ResellerRankQualificationMetricsService $metrics,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function payloadFor(?User $actor): ?array
    {
        if (! $this->access->canViewCompanyRank($actor) || ! $actor instanceof User) {
            return null;
        }

        if (! $this->rankTablesReady()) {
            return [
                'available' => false,
            ];
        }

        $company = $actor->company;
        if (! $company instanceof Company) {
            return [
                'available' => false,
            ];
        }

        $metrics = $this->metrics->metricsForCompany($company);
        $rank = ResellerCompanyRank::query()
            ->where('reseller_company_id', $company->id)
            ->first();

        $award = ResellerCompanyRankAward::query()
            ->where('reseller_company_id', $company->id)
            ->whereNull('acknowledged_at')
            ->orderByDesc('id')
            ->first();

        return [
            'available' => (bool) $metrics['qualifies_for_lkr_rank'],
            'current_rank_code' => $rank?->current_rank_code,
            'eligible_delivered_orders' => (int) $metrics['eligible_delivered_orders'],
            'eligible_net_cash_paid' => (string) $metrics['net_lkr_cash'],
            'pending_upgrade' => $rank?->pending_rank_code !== null
                && ResellerRankCatalog::isHigher($rank->pending_rank_code, $rank->current_rank_code),
            'pending_rank_code' => $rank?->pending_rank_code,
            'unacknowledged_award' => $award === null ? null : [
                'uuid' => (string) $award->uuid,
                'rank_code' => (string) $award->rank_code,
            ],
            'catalog' => ResellerRankCatalog::keyedByCode(),
        ];
    }

    private function rankTablesReady(): bool
    {
        return Schema::hasTable('reseller_company_ranks')
            && Schema::hasTable('reseller_company_rank_awards');
    }
}
