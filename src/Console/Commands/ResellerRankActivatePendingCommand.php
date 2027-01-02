<?php

namespace Feeder\Core\Console\Commands;

use Feeder\Core\Services\ResellerRank\ResellerRankLifecycleService;
use Feeder\Core\Support\ResellerRankCatalog;
use Illuminate\Console\Command;
use Throwable;

/**
 * Activates still-qualified pending ranks whose Colombo activation date is due.
 *
 * Does not perform historical launch backfill.
 */
class ResellerRankActivatePendingCommand extends Command
{
    protected $signature = 'reseller-rank:activate-pending';

    protected $description = 'Activate due pending reseller ranks in Asia/Colombo after revalidation';

    public function handle(ResellerRankLifecycleService $lifecycle): int
    {
        $now = now(ResellerRankCatalog::TIMEZONE);

        try {
            $activated = $lifecycle->activateDueRanks($now);
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Activated '.$activated.' reseller company ranks. Historical backfill was not run.');

        return self::SUCCESS;
    }
}
