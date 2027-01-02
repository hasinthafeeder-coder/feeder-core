<?php

namespace Feeder\Core\Services\ResellerRank;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\ResellerCompanyRank;
use Feeder\Core\Models\ResellerCompanyRankAward;
use Feeder\Core\Models\User;
use Feeder\Core\Support\ResellerRankCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Rank pending-upgrade and activation lifecycle.
 *
 * Does not perform historical launch backfill. Never downgrades an activated rank.
 */
class ResellerRankLifecycleService
{
    public function __construct(
        private readonly ResellerRankQualificationMetricsService $metrics,
        private readonly ResellerRankAccessService $access,
    ) {}

    public function evaluatePendingForCompany(Company $company, ?CarbonInterface $at = null): ?ResellerCompanyRank
    {
        $this->assertRankTablesReady();

        $now = $this->colomboNow($at);
        $metrics = $this->metrics->metricsForCompany($company);

        return DB::transaction(function () use ($company, $now, $metrics): ResellerCompanyRank {
            $rank = $this->lockOrCreateRank((int) $company->id);
            $candidate = $metrics['candidate_rank_code'];

            $rank->last_evaluated_at = $now;

            if (! $metrics['qualifies_for_lkr_rank']) {
                $rank->save();

                return $rank->fresh() ?? $rank;
            }

            if ($candidate !== null && ResellerRankCatalog::isHigher($candidate, $rank->current_rank_code)) {
                if ($rank->pending_rank_code !== $candidate) {
                    $rank->pending_rank_code = $candidate;
                    $rank->pending_qualified_at = $now;
                    $rank->pending_activation_on = $now->startOfMonth()->addMonth()->toDateString();
                }
            } elseif (
                $rank->pending_rank_code !== null
                && ($candidate === null || ! ResellerRankCatalog::isHigher($rank->pending_rank_code, $rank->current_rank_code)
                    || ResellerRankCatalog::isHigher($rank->pending_rank_code, $candidate))
            ) {
                if ($candidate !== null && ResellerRankCatalog::isHigher($candidate, $rank->current_rank_code)) {
                    $rank->pending_rank_code = $candidate;
                    $rank->pending_qualified_at = $now;
                    $rank->pending_activation_on = $now->startOfMonth()->addMonth()->toDateString();
                } else {
                    $rank->pending_rank_code = null;
                    $rank->pending_qualified_at = null;
                    $rank->pending_activation_on = null;
                }
            }

            $rank->save();

            return $rank->fresh() ?? $rank;
        });
    }

    public function activateDueRanks(?CarbonInterface $at = null): int
    {
        $this->assertRankTablesReady();

        $now = $this->colomboNow($at);
        $activated = 0;

        ResellerCompanyRank::query()
            ->whereNotNull('pending_rank_code')
            ->whereNotNull('pending_activation_on')
            ->whereDate('pending_activation_on', '<=', $now->toDateString())
            ->orderBy('id')
            ->chunkById(100, function ($ranks) use ($now, &$activated): void {
                foreach ($ranks as $rank) {
                    if ($this->activateCompany((int) $rank->reseller_company_id, $now)) {
                        $activated++;
                    }
                }
            });

        return $activated;
    }

    public function activateCompany(int $resellerCompanyId, ?CarbonInterface $at = null): bool
    {
        $this->assertRankTablesReady();

        $now = $this->colomboNow($at);
        $company = Company::query()->find($resellerCompanyId);

        if (! $company instanceof Company) {
            return false;
        }

        $metrics = $this->metrics->metricsForCompany($company);

        return DB::transaction(function () use ($company, $now, $metrics): bool {
            $rank = $this->lockOrCreateRank((int) $company->id);
            $pending = $rank->pending_rank_code;

            if ($pending === null) {
                $rank->last_evaluated_at = $now;
                $rank->save();

                return false;
            }

            $candidate = $metrics['candidate_rank_code'];
            $stillQualified = $metrics['qualifies_for_lkr_rank']
                && $candidate !== null
                && ResellerRankCatalog::indexOf($candidate) >= ResellerRankCatalog::indexOf($pending);

            if (! $stillQualified) {
                if ($candidate !== null && ResellerRankCatalog::isHigher($candidate, $rank->current_rank_code)) {
                    $rank->pending_rank_code = $candidate;
                    $rank->pending_qualified_at = $now;
                    $rank->pending_activation_on = $now->startOfMonth()->addMonth()->toDateString();
                } else {
                    $rank->pending_rank_code = null;
                    $rank->pending_qualified_at = null;
                    $rank->pending_activation_on = null;
                }

                $rank->last_evaluated_at = $now;
                $rank->save();

                return false;
            }

            $activateCode = $candidate;

            if (! ResellerRankCatalog::isHigher($activateCode, $rank->current_rank_code)) {
                $rank->pending_rank_code = null;
                $rank->pending_qualified_at = null;
                $rank->pending_activation_on = null;
                $rank->last_evaluated_at = $now;
                $rank->save();

                return false;
            }

            $qualifiedAt = $rank->pending_qualified_at ?? $now;
            $this->recordAwardsThrough($company, $rank->current_rank_code, $activateCode, $qualifiedAt, $now);

            $rank->current_rank_code = $activateCode;
            $rank->current_rank_activated_at = $now;
            $rank->pending_rank_code = null;
            $rank->pending_qualified_at = null;
            $rank->pending_activation_on = null;
            $rank->last_evaluated_at = $now;
            $rank->save();

            return true;
        });
    }

    public function acknowledgeAward(User $actor, ResellerCompanyRankAward $award): ResellerCompanyRankAward
    {
        if (! $this->access->canViewCompanyRank($actor)) {
            throw new RuntimeException('Only the reseller company owner can acknowledge a rank award.');
        }

        if ((int) $award->reseller_company_id !== (int) $actor->company_id) {
            throw new RuntimeException('Award does not belong to the actor company.');
        }

        if ($award->acknowledged_at !== null) {
            return $award;
        }

        $award->acknowledged_at = now();
        $award->acknowledged_by = $actor->id;
        $award->save();

        return $award->fresh() ?? $award;
    }

    private function recordAwardsThrough(
        Company $company,
        ?string $currentCode,
        string $activateCode,
        CarbonInterface $qualifiedAt,
        CarbonInterface $awardedAt,
    ): void {
        $currentIndex = ResellerRankCatalog::indexOf($currentCode);
        $activateIndex = ResellerRankCatalog::indexOf($activateCode);
        $ranks = ResellerRankCatalog::ranks();

        for ($index = $currentIndex + 1; $index <= $activateIndex; $index++) {
            $rankCode = $ranks[$index]['code'];

            ResellerCompanyRankAward::query()->firstOrCreate(
                [
                    'reseller_company_id' => $company->id,
                    'rank_code' => $rankCode,
                ],
                [
                    'qualified_at' => $qualifiedAt,
                    'awarded_at' => $awardedAt,
                ],
            );
        }
    }

    private function lockOrCreateRank(int $companyId): ResellerCompanyRank
    {
        $existing = ResellerCompanyRank::query()
            ->where('reseller_company_id', $companyId)
            ->lockForUpdate()
            ->first();

        if ($existing instanceof ResellerCompanyRank) {
            return $existing;
        }

        return ResellerCompanyRank::query()->create([
            'reseller_company_id' => $companyId,
        ]);
    }

    private function colomboNow(?CarbonInterface $at): CarbonImmutable
    {
        $now = $at === null
            ? CarbonImmutable::now(ResellerRankCatalog::TIMEZONE)
            : CarbonImmutable::parse($at)->timezone(ResellerRankCatalog::TIMEZONE);

        return $now;
    }

    private function assertRankTablesReady(): void
    {
        if (! Schema::hasTable('reseller_company_ranks') || ! Schema::hasTable('reseller_company_rank_awards')) {
            throw new RuntimeException('Reseller rank tables are not available.');
        }
    }
}
