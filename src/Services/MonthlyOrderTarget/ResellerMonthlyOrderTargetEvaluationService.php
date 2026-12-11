<?php

namespace Feeder\Core\Services\MonthlyOrderTarget;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ResellerMonthlyOrderTargetObligationStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\ResellerMonthlyOrderTargetObligation;
use Feeder\Core\Models\User;
use Feeder\Core\Enums\NotificationAudienceType;
use Feeder\Core\Enums\NotificationType;
use Feeder\Core\Services\Notification\NotificationPublicationService;
use Feeder\Core\Services\Notification\PublishNotificationData;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Idempotent monthly evaluation of reseller eligible-order targets.
 *
 * Safe to re-run: unique (company, market, period) plus row locks prevent
 * duplicate obligations. Met targets never suspend. Grace-period companies
 * are skipped. Already-paid or auto-suspend-suppressed obligations are preserved.
 */
class ResellerMonthlyOrderTargetEvaluationService
{
    public function __construct(
        private readonly ResellerMonthlyOrderTargetSettingsService $settings,
        private readonly ResellerMonthlyOrderTargetGracePeriod $grace,
        private readonly ResellerMonthlyOrderTargetEligibleOrderCounter $counter,
        private readonly ResellerMonthlyOrderTargetSuspensionService $suspensions,
        private readonly MarketBusinessDateResolver $businessDates,
        private readonly NotificationPublicationService $notifications,
    ) {}

    /**
     * @return array{
     *     markets: list<array<string, mixed>>,
     *     evaluated: int,
     *     missed: int,
     *     met: int,
     *     skipped: int,
     *     outcome: string,
     *     message: string
     * }
     */
    public function evaluate(?User $actor = null): array
    {
        $markets = Market::query()
            ->with(['currency'])
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        $marketResults = [];
        $evaluated = 0;
        $missed = 0;
        $met = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($markets as $market) {
            try {
                $result = $this->evaluateMarket($market, $actor);
                $marketResults[] = $result;
                $evaluated += (int) ($result['evaluated'] ?? 0);
                $missed += (int) ($result['missed'] ?? 0);
                $met += (int) ($result['met'] ?? 0);
                $skipped += (int) ($result['skipped'] ?? 0);
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
                $marketResults[] = [
                    'status' => 'failed',
                    'market_code' => $market->code,
                    'detail' => $exception->getMessage(),
                ];
            }
        }

        $outcome = $failed > 0 ? ($evaluated > 0 ? 'partial' : 'failed') : 'success';

        return [
            'markets' => $marketResults,
            'evaluated' => $evaluated,
            'missed' => $missed,
            'met' => $met,
            'skipped' => $skipped,
            'outcome' => $outcome,
            'message' => sprintf(
                'Monthly order-target evaluation finished: evaluated=%d met=%d missed=%d skipped=%d failed_markets=%d',
                $evaluated,
                $met,
                $missed,
                $skipped,
                $failed,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function evaluateMarket(Market $market, ?User $actor = null): array
    {
        $config = $this->settings->getConfig($market);
        $period = $this->grace->previousCompletedPeriod($market);

        if (! $config['configured']) {
            return [
                'status' => 'skipped',
                'market_code' => $market->code,
                'period' => sprintf('%04d-%02d', $period['year'], $period['month']),
                'detail' => 'Market monthly order-target settings are not configured.',
                'evaluated' => 0,
                'missed' => 0,
                'met' => 0,
                'skipped' => 0,
            ];
        }

        if (! ($config['enforcement_enabled'] ?? false)) {
            return [
                'status' => 'skipped',
                'market_code' => $market->code,
                'period' => sprintf('%04d-%02d', $period['year'], $period['month']),
                'detail' => 'Enforcement disabled for market.',
                'evaluated' => 0,
                'missed' => 0,
                'met' => 0,
                'skipped' => 0,
            ];
        }

        $companies = $this->eligibleCompanies($market);
        $evaluated = 0;
        $missed = 0;
        $met = 0;
        $skipped = 0;

        foreach ($companies as $company) {
            $outcome = $this->evaluateCompanyMarketPeriod(
                $company,
                $market,
                (int) $period['year'],
                (int) $period['month'],
                $config,
                $actor,
            );

            $evaluated += $outcome === 'skipped' ? 0 : 1;
            $skipped += $outcome === 'skipped' ? 1 : 0;
            $missed += $outcome === 'missed' ? 1 : 0;
            $met += $outcome === 'met' ? 1 : 0;
        }

        return [
            'status' => 'success',
            'market_code' => $market->code,
            'period' => sprintf('%04d-%02d', $period['year'], $period['month']),
            'detail' => sprintf('evaluated=%d met=%d missed=%d skipped=%d', $evaluated, $met, $missed, $skipped),
            'evaluated' => $evaluated,
            'missed' => $missed,
            'met' => $met,
            'skipped' => $skipped,
        ];
    }

    /**
     * @param  array{target: int|null, fine: string|null, enforcement_enabled: bool|null, configured: bool}  $config
     * @return 'met'|'missed'|'skipped'
     */
    public function evaluateCompanyMarketPeriod(
        Company $company,
        Market $market,
        int $year,
        int $month,
        array $config,
        ?User $actor = null,
    ): string {
        if (! $this->grace->isPeriodEnforceable($company, $market, $year, $month)) {
            return 'skipped';
        }

        if (! ($config['configured'] ?? false) || ! ($config['enforcement_enabled'] ?? false)) {
            return 'skipped';
        }

        $target = (int) $config['target'];
        $fine = (string) $config['fine'];
        $timezone = $this->businessDates->timezoneFor($market);
        $currency = $market->currency;

        if ($currency === null || ! filled($currency->iso_code)) {
            return 'skipped';
        }

        return DB::transaction(function () use (
            $company,
            $market,
            $year,
            $month,
            $target,
            $fine,
            $timezone,
            $currency,
            $actor,
        ): string {
            $existing = ResellerMonthlyOrderTargetObligation::query()
                ->where('reseller_company_id', $company->id)
                ->where('market_id', $market->id)
                ->where('period_year', $year)
                ->where('period_month', $month)
                ->lockForUpdate()
                ->first();

            // Paid obligations are historical — refresh count only, never reopen.
            if (
                $existing !== null
                && $existing->status === ResellerMonthlyOrderTargetObligationStatus::PAID
            ) {
                $count = $this->counter->countForCompany((int) $company->id, $market, $year, $month);
                $existing->update([
                    'eligible_order_count' => $count,
                    'evaluated_at' => now(),
                ]);

                return 'met';
            }

            $count = $this->counter->countForCompany((int) $company->id, $market, $year, $month);
            $met = $count >= $target;

            $payload = [
                'reseller_owner_user_id' => $company->owner_user_id,
                'market_code_snapshot' => (string) $market->code,
                'timezone_snapshot' => $timezone,
                'target_count_snapshot' => $existing?->target_count_snapshot ?? $target,
                'eligible_order_count' => $count,
                'fine_amount_snapshot' => $existing?->fine_amount_snapshot ?? $fine,
                'currency_id' => $existing?->currency_id ?? (int) $currency->id,
                'currency_code_snapshot' => $existing?->currency_code_snapshot ?? strtoupper((string) $currency->iso_code),
                'enforcement_enabled_snapshot' => true,
                'status' => $met
                    ? ResellerMonthlyOrderTargetObligationStatus::MET->value
                    : ResellerMonthlyOrderTargetObligationStatus::MISSED->value,
                'target_met' => $met,
                'evaluated_at' => now(),
            ];

            if ($existing === null) {
                $obligation = ResellerMonthlyOrderTargetObligation::query()->create([
                    'reseller_company_id' => $company->id,
                    'market_id' => $market->id,
                    'period_year' => $year,
                    'period_month' => $month,
                    ...$payload,
                ]);
            } else {
                // Preserve paid status and suppression / payment metadata.
                if ($existing->status === ResellerMonthlyOrderTargetObligationStatus::PAID) {
                    $payload['status'] = ResellerMonthlyOrderTargetObligationStatus::PAID->value;
                    $payload['target_met'] = $existing->target_met;
                }

                $existing->update($payload);
                $obligation = $existing->fresh();
            }

            if ($met) {
                return 'met';
            }

            $this->suspensions->applyForMissedObligation($obligation, $actor);
            $this->notifyMissedTarget($obligation->fresh(), $actor);

            return 'missed';
        });
    }

    /**
     * @return Collection<int, Company>
     */
    private function eligibleCompanies(Market $market): Collection
    {
        return Company::query()
            ->whereHas('portal', fn ($q) => $q->where('code', PortalCode::RESELLER->value))
            ->whereIn('status', [
                CompanyStatus::ACTIVE->value,
                CompanyStatus::SUSPENDED->value,
            ])
            ->whereHas('allowedMarkets', fn ($q) => $q->where('markets.id', $market->id))
            ->whereHas('owner', fn ($q) => $q->whereIn('status', [
                UserStatus::ACTIVE->value,
                UserStatus::SUSPENDED->value,
            ]))
            ->orderBy('id')
            ->get();
    }

    private function notifyMissedTarget(
        ResellerMonthlyOrderTargetObligation $obligation,
        ?User $actor,
    ): void {
        if ($obligation->notification_sent_at !== null) {
            return;
        }

        if ($obligation->reseller_owner_user_id === null || $actor === null) {
            return;
        }

        $sourceKey = sprintf(
            'finance.monthly_order_target.missed:%d:%d:%04d-%02d',
            $obligation->reseller_company_id,
            $obligation->market_id,
            $obligation->period_year,
            $obligation->period_month,
        );

        try {
            $this->notifications->publishFinancialEvent(
                $actor,
                new PublishNotificationData(
                    type: NotificationType::FINANCIAL_CORRECTION,
                    title: 'Monthly order target missed — account suspended',
                    body: sprintf(
                        "Your account is suspended for missing the monthly eligible-order target.\n"
                        ."Period: %s\n"
                        ."Target: %d\n"
                        ."Eligible delivered orders: %d\n"
                        ."Fine: %s %s\n"
                        .'Upload proof of payment from the compliance page to request review.',
                        $obligation->periodLabel(),
                        $obligation->target_count_snapshot,
                        $obligation->eligible_order_count,
                        $obligation->fine_amount_snapshot,
                        $obligation->currency_code_snapshot,
                    ),
                    audienceType: NotificationAudienceType::SELECTED_RESELLER_USERS,
                    recipientUserIds: [(int) $obligation->reseller_owner_user_id],
                    sourceEventType: 'finance.monthly_order_target.missed',
                    sourceEventKey: $sourceKey,
                ),
            );

            $obligation->update(['notification_sent_at' => now()]);
        } catch (Throwable $exception) {
            Log::warning('monthly_order_target.notification_failed', [
                'obligation_id' => $obligation->id,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
