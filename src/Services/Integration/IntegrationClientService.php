<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\IntegrationAuditEventType;
use Feeder\Core\Enums\IntegrationClientStatus;
use Feeder\Core\Enums\IntegrationProvider;
use Feeder\Core\Models\IntegrationClient;
use Feeder\Core\Services\UuidService;
use Feeder\Core\Support\Integration\IntegrationSecretHasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class IntegrationClientService
{
    public function __construct(
        private readonly IntegrationAuditLogger $auditLogger,
    ) {
    }

    /**
     * @return array{client: IntegrationClient, secret: string}
     */
    public function create(
        string $name,
        string $environmentNamespace,
        IntegrationProvider $provider = IntegrationProvider::SELLORA,
        ?array $allowedIps = null,
    ): array {
        $environmentNamespace = trim($environmentNamespace);
        $name = trim($name);

        if ($environmentNamespace === '' || $name === '') {
            throw new InvalidArgumentException('Client name and environment namespace are required.');
        }

        $secret = $this->generateSecret();

        $client = DB::transaction(function () use ($name, $environmentNamespace, $provider, $allowedIps, $secret) {
            return IntegrationClient::query()->create([
                'uuid' => 'ic_'.Str::lower(UuidService::generate(16)),
                'provider' => $provider->value,
                'name' => $name,
                'environment_namespace' => $environmentNamespace,
                'secret_hash' => IntegrationSecretHasher::hashSecret($secret),
                'secret_hash_previous' => null,
                'previous_secret_expires_at' => null,
                'status' => IntegrationClientStatus::ACTIVE->value,
                'allowed_ips' => $allowedIps,
                'disabled_at' => null,
            ]);
        });

        $this->auditLogger->record(
            IntegrationAuditEventType::CLIENT_CREATED,
            $provider,
            clientId: (int) $client->id,
            meta: [
                'client_uuid' => $client->uuid,
                'environment_namespace' => $environmentNamespace,
            ],
        );

        return [
            'client' => $client,
            'secret' => $secret,
        ];
    }

    /**
     * @return array{client: IntegrationClient, secret: string}
     */
    public function rotateSecret(IntegrationClient $client, int $previousValidSeconds = 3600): array
    {
        $secret = $this->generateSecret();

        $client = DB::transaction(function () use ($client, $secret, $previousValidSeconds) {
            /** @var IntegrationClient $locked */
            $locked = IntegrationClient::query()->whereKey($client->id)->lockForUpdate()->firstOrFail();

            $locked->forceFill([
                'secret_hash_previous' => $locked->secret_hash,
                'previous_secret_expires_at' => now()->addSeconds(max(60, $previousValidSeconds)),
                'secret_hash' => IntegrationSecretHasher::hashSecret($secret),
            ])->save();

            return $locked->fresh();
        });

        $this->auditLogger->record(
            IntegrationAuditEventType::CLIENT_SECRET_ROTATED,
            $client->provider instanceof IntegrationProvider
                ? $client->provider
                : IntegrationProvider::from((string) $client->provider),
            clientId: (int) $client->id,
            meta: [
                'client_uuid' => $client->uuid,
            ],
        );

        return [
            'client' => $client,
            'secret' => $secret,
        ];
    }

    public function disable(IntegrationClient $client): IntegrationClient
    {
        $client = DB::transaction(function () use ($client) {
            /** @var IntegrationClient $locked */
            $locked = IntegrationClient::query()->whereKey($client->id)->lockForUpdate()->firstOrFail();

            $locked->forceFill([
                'status' => IntegrationClientStatus::DISABLED->value,
                'disabled_at' => now(),
            ])->save();

            return $locked->fresh();
        });

        $this->auditLogger->record(
            IntegrationAuditEventType::CLIENT_DISABLED,
            $client->provider instanceof IntegrationProvider
                ? $client->provider
                : IntegrationProvider::from((string) $client->provider),
            clientId: (int) $client->id,
            meta: [
                'client_uuid' => $client->uuid,
            ],
        );

        return $client;
    }

    private function generateSecret(): string
    {
        return 'iks_'.bin2hex(random_bytes(32));
    }
}
