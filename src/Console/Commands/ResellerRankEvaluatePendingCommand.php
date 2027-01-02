<?php

namespace Feeder\Core\Console\Commands;

use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Models\Company;
use Feeder\Core\Services\ResellerRank\ResellerRankLifecycleService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Records pending rank upgrades for the current Colombo month.
 *
 * Does not activate ranks and does not perform historical backfill.
 */
class ResellerRankEvaluatePendingCommand extends Command
{
    protected $signature = 'reseller-rank:evaluate-pending
                            {--company= : Limit evaluation to one reseller company id}';

    protected $description = 'Evaluate reseller company rank metrics and record pending upgrades without activating them';

    public function handle(ResellerRankLifecycleService $lifecycle): int
    {
        $companyOption = $this->option('company');
        $query = Company::query()
            ->whereHas('portal', static function ($portal): void {
                $portal->where('code', PortalCode::RESELLER->value);
            })
            ->orderBy('id');

        if ($companyOption !== null && $companyOption !== '') {
            if (! ctype_digit((string) $companyOption) || (int) $companyOption < 1) {
                $this->error('The --company option must be a positive integer company id.');

                return self::FAILURE;
            }

            $query->whereKey((int) $companyOption);
        }

        $evaluated = 0;

        try {
            $query->chunkById(50, function ($companies) use ($lifecycle, &$evaluated): void {
                foreach ($companies as $company) {
                    $lifecycle->evaluatePendingForCompany($company);
                    $evaluated++;
                }
            });
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Evaluated pending reseller ranks for '.$evaluated.' companies. No ranks were activated.');

        return self::SUCCESS;
    }
}
