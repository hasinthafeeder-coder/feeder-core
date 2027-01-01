<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\IntegrationAuditEventType;
use Feeder\Core\Enums\IntegrationGrantStatus;
use Feeder\Core\Enums\IntegrationProvider;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\IntegrationClient;
use Feeder\Core\Models\IntegrationGrant;
use Feeder\Core\Models\User;
use Feeder\Core\Services\UuidService;
use Feeder\Core\Support\Integration\IntegrationDatabaseErrors;
use Feeder\Core\Support\Integration\IntegrationSecretHasher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SelloraGrantService
{
    public const DEFAULT_SCOPES = [
        'business:read',
        'eligibility:read',
        'catalog:read',
        'grant:read',
        'grant:revoke',
    ];

    public function __construct(
        private readonly SelloraGrantAuthorization $authorization,
        private readonly IntegrationAuditLogger $auditLogger,
    ) {
    }

    /**
     * Idempotent connect for the actor's own company (session-derived).
     *
     * @return array{grant: IntegrationGrant, grant_token: string|null, created: bool}
     */
    public function connect(
        User $actor,
        IntegrationClient $client,
        ?string $externalTenantId = null,
        ?string $requestId = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): array {
        $context = $this->authorization->assertCanManage($actor);
        $company = $context['company'];
        $catalogPrincipal = $this->authorization->resolveCatalogPrincipal($company);

        $environmentNamespace = (string) config('feeder.integration.environment_namespace', '');
        if ($environmentNamespace === '') {
            throw ValidationException::withMessages([
                'environment' => ['FEEDER_INTEGRATION_ENV is not configured.'],
            ]);
        }

        if ($client->environment_namespace !== $environmentNamespace) {
            throw ValidationException::withMessages([
                'client' => ['Integration client environment does not match this Feeder environment.'],
            ]);
        }

        if (! $client->isActive()) {
            throw ValidationException::withMessages([
                'client' => ['The integration client is disabled.'],
            ]);
        }

        $result = DB::transaction(function () use (
            $actor,
            $client,
            $company,
            $catalogPrincipal,
            $environmentNamespace,
            $externalTenantId,
        ) {
            /** @var IntegrationGrant|null $existing */
            $existing = IntegrationGrant::query()
                ->where('provider', IntegrationProvider::SELLORA->value)
                ->where('environment_namespace', $environmentNamespace)
                ->where('company_id', $company->id)
                ->where('status', IntegrationGrantStatus::ACTIVE->value)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ((int) $existing->integration_client_id !== (int) $client->id) {
                    throw ValidationException::withMessages([
                        'grant' => ['An active Sellora grant already exists for a different client.'],
                    ]);
                }

                if ($externalTenantId !== null && $externalTenantId !== '') {
                    $this->bindExternalTenantId($existing, $externalTenantId);
                }

                return [
                    'grant' => $existing->fresh(['company', 'client']),
                    'grant_token' => null,
                    'created' => false,
                ];
            }

            $token = $this->generateGrantToken();

            try {
                $grant = IntegrationGrant::query()->create([
                    'uuid' => 'ig_'.Str::lower(UuidService::generate(16)),
                    'provider' => IntegrationProvider::SELLORA->value,
                    'integration_client_id' => $client->id,
                    'company_id' => $company->id,
                    'environment_namespace' => $environmentNamespace,
                    'authorized_by_user_id' => $actor->id,
                    'catalog_principal_user_id' => $catalogPrincipal->id,
                    'external_tenant_id' => $this->normalizeExternalTenantId($externalTenantId),
                    'grant_token_hash' => IntegrationSecretHasher::hashGrantToken($token),
                    'scopes' => self::DEFAULT_SCOPES,
                    'status' => IntegrationGrantStatus::ACTIVE->value,
                    'active_company_guard' => $company->id,
                    'authorized_at' => now(),
                    'expires_at' => null,
                    'revoked_at' => null,
                    'revoked_by_user_id' => null,
                    'revocation_reason' => null,
                    'revoked_by_actor' => null,
                ]);
            } catch (QueryException $exception) {
                // Concurrent connect: active_company_guard unique index is the
                // durable guard. Convert races into idempotent outcomes.
                if (! IntegrationDatabaseErrors::isUniqueViolation($exception)) {
                    throw $exception;
                }

                /** @var IntegrationGrant|null $raced */
                $raced = IntegrationGrant::query()
                    ->where('provider', IntegrationProvider::SELLORA->value)
                    ->where('environment_namespace', $environmentNamespace)
                    ->where('company_id', $company->id)
                    ->where('status', IntegrationGrantStatus::ACTIVE->value)
                    ->lockForUpdate()
                    ->first();

                if ($raced === null) {
                    throw $exception;
                }

                if ((int) $raced->integration_client_id !== (int) $client->id) {
                    throw ValidationException::withMessages([
                        'grant' => ['An active Sellora grant already exists for a different client.'],
                    ]);
                }

                if ($externalTenantId !== null && $externalTenantId !== '') {
                    $this->bindExternalTenantId($raced, $externalTenantId);
                }

                return [
                    'grant' => $raced->fresh(['company', 'client']),
                    'grant_token' => null,
                    'created' => false,
                ];
            }

            return [
                'grant' => $grant->fresh(['company', 'client']),
                'grant_token' => $token,
                'created' => true,
            ];
        });

        if ($result['created']) {
            $this->auditLogger->record(
                IntegrationAuditEventType::GRANT_CREATED,
                IntegrationProvider::SELLORA,
                clientId: (int) $client->id,
                grantId: (int) $result['grant']->id,
                companyId: (int) $company->id,
                actorUserId: (int) $actor->id,
                requestId: $requestId,
                ip: $ip,
                userAgent: $userAgent,
                meta: [
                    'grant_uuid' => $result['grant']->uuid,
                    'company_uuid' => $company->uuid,
                ],
            );
        }

        return $result;
    }

    /**
     * Feeder session revoke (owner or manage permission).
     */
    public function revokeByFeederUser(
        User $actor,
        ?string $reason = null,
        ?string $requestId = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): IntegrationGrant {
        $context = $this->authorization->assertCanManage($actor);
        $company = $context['company'];
        $environmentNamespace = (string) config('feeder.integration.environment_namespace', '');

        $grant = DB::transaction(function () use ($actor, $company, $environmentNamespace, $reason) {
            /** @var IntegrationGrant|null $existing */
            $existing = IntegrationGrant::query()
                ->where('provider', IntegrationProvider::SELLORA->value)
                ->where('environment_namespace', $environmentNamespace)
                ->where('company_id', $company->id)
                ->where('status', IntegrationGrantStatus::ACTIVE->value)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                /** @var IntegrationGrant|null $revoked */
                $revoked = IntegrationGrant::query()
                    ->where('provider', IntegrationProvider::SELLORA->value)
                    ->where('environment_namespace', $environmentNamespace)
                    ->where('company_id', $company->id)
                    ->where('status', IntegrationGrantStatus::REVOKED->value)
                    ->orderByDesc('id')
                    ->first();

                if ($revoked !== null) {
                    return $revoked;
                }

                throw ValidationException::withMessages([
                    'grant' => ['No Sellora grant exists for this company.'],
                ]);
            }

            return $this->markRevoked(
                $existing,
                reason: $reason,
                revokedByUserId: (int) $actor->id,
                revokedByActor: 'feeder_user',
            );
        });

        $this->auditLogger->record(
            IntegrationAuditEventType::GRANT_REVOKED,
            IntegrationProvider::SELLORA,
            clientId: (int) $grant->integration_client_id,
            grantId: (int) $grant->id,
            companyId: (int) $grant->company_id,
            actorUserId: (int) $actor->id,
            requestId: $requestId,
            ip: $ip,
            userAgent: $userAgent,
            meta: [
                'grant_uuid' => $grant->uuid,
                'revoked_by_actor' => 'feeder_user',
            ],
        );

        return $grant;
    }

    /**
     * Sellora self-revocation for the authenticated client's own grant only.
     */
    public function revokeByService(
        IntegrationClient $client,
        IntegrationGrant $grant,
        ?string $reason = null,
        ?string $requestId = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): IntegrationGrant {
        if ((int) $grant->integration_client_id !== (int) $client->id) {
            throw ValidationException::withMessages([
                'grant' => ['Cannot revoke a grant belonging to another client.'],
            ]);
        }

        $result = DB::transaction(function () use ($grant, $reason) {
            /** @var IntegrationGrant $locked */
            $locked = IntegrationGrant::query()->whereKey($grant->id)->lockForUpdate()->firstOrFail();

            $status = $locked->status instanceof IntegrationGrantStatus
                ? $locked->status
                : IntegrationGrantStatus::tryFrom((string) $locked->status);

            if ($status === IntegrationGrantStatus::REVOKED) {
                return [
                    'grant' => $locked,
                    'changed' => false,
                ];
            }

            return [
                'grant' => $this->markRevoked(
                    $locked,
                    reason: $reason,
                    revokedByUserId: null,
                    revokedByActor: 'sellora_service',
                ),
                'changed' => true,
            ];
        });

        if ($result['changed']) {
            $this->auditLogger->record(
                IntegrationAuditEventType::GRANT_REVOKED,
                $result['grant']->provider instanceof IntegrationProvider
                    ? $result['grant']->provider
                    : (IntegrationProvider::tryFrom((string) $result['grant']->provider) ?? IntegrationProvider::SELLORA),
                clientId: (int) $client->id,
                grantId: (int) $result['grant']->id,
                companyId: (int) $result['grant']->company_id,
                requestId: $requestId,
                ip: $ip,
                userAgent: $userAgent,
                meta: [
                    'grant_uuid' => $result['grant']->uuid,
                    'revoked_by_actor' => $result['grant']->providerValue() === IntegrationProvider::BIZBOT->value
                        ? 'bizbot_service'
                        : 'sellora_service',
                ],
            );
        }

        return $result['grant'];
    }

    public function findActiveForCompany(Company $company): ?IntegrationGrant
    {
        $environmentNamespace = (string) config('feeder.integration.environment_namespace', '');

        return IntegrationGrant::query()
            ->where('provider', IntegrationProvider::SELLORA->value)
            ->where('environment_namespace', $environmentNamespace)
            ->where('company_id', $company->id)
            ->where('status', IntegrationGrantStatus::ACTIVE->value)
            ->first();
    }

    private function markRevoked(
        IntegrationGrant $grant,
        ?string $reason,
        ?int $revokedByUserId,
        string $revokedByActor,
    ): IntegrationGrant {
        $grant->forceFill([
            'status' => IntegrationGrantStatus::REVOKED->value,
            'active_company_guard' => null,
            'revoked_at' => $grant->revoked_at ?? now(),
            'revoked_by_user_id' => $revokedByUserId ?? $grant->revoked_by_user_id,
            'revocation_reason' => $reason !== null
                ? substr($reason, 0, 255)
                : $grant->revocation_reason,
            'revoked_by_actor' => $revokedByActor,
            // Keep grant_token_hash so Sellora can call revoke idempotently.
            // Protected endpoints still reject status=revoked.
            'grant_token_hash_previous' => null,
            'previous_token_expires_at' => null,
        ])->save();

        return $grant->fresh();
    }

    private function bindExternalTenantId(IntegrationGrant $grant, string $externalTenantId): void
    {
        $normalized = $this->normalizeExternalTenantId($externalTenantId);

        if ($normalized === null) {
            return;
        }

        if ($grant->external_tenant_id === null || $grant->external_tenant_id === '') {
            $grant->forceFill(['external_tenant_id' => $normalized])->save();

            return;
        }

        if ($grant->external_tenant_id !== $normalized) {
            throw ValidationException::withMessages([
                'external_tenant_id' => ['External tenant is already bound to a different value.'],
            ]);
        }
    }

    private function normalizeExternalTenantId(?string $externalTenantId): ?string
    {
        if ($externalTenantId === null) {
            return null;
        }

        $trimmed = trim($externalTenantId);

        return $trimmed === '' ? null : substr($trimmed, 0, 191);
    }

    private function generateGrantToken(): string
    {
        return 'igt_'.bin2hex(random_bytes(32));
    }
}
