<?php

namespace Feeder\Core\Console\Commands;

use Feeder\Core\Enums\IntegrationProvider;
use Feeder\Core\Services\Integration\IntegrationClientService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class CreateIntegrationClientCommand extends Command
{
    protected $signature = 'integration:create-client
                            {name : Display name for the integration client}
                            {--provider=bizbot : sellora or bizbot}
                            {--env= : Environment namespace; defaults to FEEDER_INTEGRATION_ENV}';

    protected $description = 'Create an Integration API service client and print the one-time secret';

    public function handle(IntegrationClientService $clients): int
    {
        $providerValue = strtolower(trim((string) $this->option('provider')));
        $provider = IntegrationProvider::tryFrom($providerValue);

        if ($provider === null) {
            $this->error('provider must be sellora or bizbot.');

            return self::FAILURE;
        }

        $environment = trim((string) ($this->option('env') ?: config('feeder.integration.environment_namespace', '')));
        if ($environment === '') {
            $this->error('FEEDER_INTEGRATION_ENV is not configured.');

            return self::FAILURE;
        }

        try {
            $created = $clients->create(
                (string) $this->argument('name'),
                $environment,
                $provider,
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Integration client created.');
        $this->line('Client UUID: '.$created['client']->uuid);
        $this->line('Provider: '.$provider->value);
        $this->line('Environment: '.$environment);
        $this->warn('Client secret (shown once): '.$created['secret']);

        return self::SUCCESS;
    }
}
