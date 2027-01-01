<?php

namespace Feeder\Core\Console\Commands;

use Feeder\Core\Services\Integration\IntegrationNonceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class PurgeIntegrationNoncesCommand extends Command
{
    protected $signature = 'integration:purge-nonces';

    protected $description = 'Delete expired Integration API request nonces';

    public function handle(IntegrationNonceService $nonces): int
    {
        if (! Schema::hasTable('integration_request_nonces')) {
            $this->warn('integration_request_nonces is not migrated yet.');

            return self::SUCCESS;
        }

        $deleted = $nonces->purgeExpired();
        $this->info('Expired nonces deleted: '.$deleted);

        return self::SUCCESS;
    }
}
