<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\IntegrationAuditEventType;
use Feeder\Core\Enums\IntegrationProvider;
use Feeder\Core\Models\IntegrationAuditEvent;
use Feeder\Core\Services\UuidService;

class IntegrationAuditLogger
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function record(
        IntegrationAuditEventType $eventType,
        IntegrationProvider $provider = IntegrationProvider::SELLORA,
        ?int $clientId = null,
        ?int $grantId = null,
        ?int $companyId = null,
        ?int $actorUserId = null,
        ?string $requestId = null,
        ?string $ip = null,
        ?string $userAgent = null,
        array $meta = [],
    ): IntegrationAuditEvent {
        $safeMeta = $this->sanitizeMeta($meta);

        return IntegrationAuditEvent::query()->create([
            'uuid' => UuidService::generate(12),
            'provider' => $provider->value,
            'integration_client_id' => $clientId,
            'integration_grant_id' => $grantId,
            'company_id' => $companyId,
            'actor_user_id' => $actorUserId,
            'event_type' => $eventType->value,
            'request_id' => $requestId,
            'ip' => $ip !== null ? substr($ip, 0, 45) : null,
            'user_agent' => $userAgent !== null ? substr($userAgent, 0, 255) : null,
            'meta' => $safeMeta === [] ? null : $safeMeta,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function sanitizeMeta(array $meta): array
    {
        $blocked = [
            'secret',
            'token',
            'grant_token',
            'password',
            'authorization',
            'signature',
            'client_secret',
            'hmac',
        ];

        $clean = [];

        foreach ($meta as $key => $value) {
            $normalized = strtolower((string) $key);

            foreach ($blocked as $needle) {
                if (str_contains($normalized, $needle)) {
                    continue 2;
                }
            }

            if (is_array($value)) {
                $clean[$key] = $this->sanitizeMeta($value);

                continue;
            }

            if (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
