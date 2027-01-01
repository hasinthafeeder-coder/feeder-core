<?php

namespace Feeder\Core\Console\Commands;

use Feeder\Core\Services\Integration\IntegrationWebhookDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class DispatchIntegrationWebhooksCommand extends Command
{
    protected $signature = 'integration:dispatch-webhooks {--limit=50 : Maximum outbox rows to attempt}';

    protected $description = 'Dispatch due Integration API webhook outbox events';

    public function handle(IntegrationWebhookDispatcher $dispatcher): int
    {
        if (! Schema::hasTable('integration_outbox_events')) {
            $this->warn('integration_outbox_events is not migrated yet.');

            return self::SUCCESS;
        }

        $delivered = $dispatcher->dispatchDue(max(1, (int) $this->option('limit')));
        $this->info('Delivered webhook events: '.$delivered);

        return self::SUCCESS;
    }
}
