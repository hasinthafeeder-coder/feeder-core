<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Models\IntegrationClient;
use Feeder\Core\Models\IntegrationGrant;
use Feeder\Core\Models\IntegrationWebhookEndpoint;
use Feeder\Core\Services\UuidService;
use Feeder\Core\Support\CredentialsEncrypter;
use Illuminate\Support\Str;

class IntegrationWebhookEndpointService
{
    public function __construct(
        private readonly CredentialsEncrypter $encrypter,
    ) {}

    public function ensureForGrant(IntegrationGrant $grant, IntegrationClient $client): ?IntegrationWebhookEndpoint
    {
        $url = trim((string) config('feeder.integration.bizbot_webhook_url', ''));
        if ($url === '') {
            return IntegrationWebhookEndpoint::query()
                ->where('integration_grant_id', $grant->id)
                ->where('status', 'active')
                ->first();
        }

        return $this->upsert($grant, $client, $url);
    }

    public function upsert(IntegrationGrant $grant, IntegrationClient $client, string $url, ?string $signingSecret = null): IntegrationWebhookEndpoint
    {
        $existing = IntegrationWebhookEndpoint::query()
            ->where('integration_grant_id', $grant->id)
            ->where('status', 'active')
            ->first();

        $configured = trim((string) config('feeder.integration.bizbot_webhook_secret', ''));
        $secret = $signingSecret ?? ($configured !== '' ? $configured : 'fwh_'.bin2hex(random_bytes(32)));

        if ($existing !== null) {
            $existing->forceFill([
                'url' => $url,
                'signing_secret_encrypted' => $this->encrypter->encryptString($secret),
                'status' => 'active',
            ])->save();

            return $existing->fresh();
        }

        return IntegrationWebhookEndpoint::query()->create([
            'uuid' => 'iwe_'.Str::lower(UuidService::generate(16)),
            'integration_client_id' => $client->id,
            'integration_grant_id' => $grant->id,
            'url' => $url,
            'signing_secret_encrypted' => $this->encrypter->encryptString($secret),
            'status' => 'active',
        ]);
    }

    public function decryptSecret(IntegrationWebhookEndpoint $endpoint): string
    {
        return $this->encrypter->decryptString((string) $endpoint->signing_secret_encrypted);
    }
}
