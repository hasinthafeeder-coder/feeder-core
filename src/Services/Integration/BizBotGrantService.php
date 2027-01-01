<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\IntegrationAuditEventType;
use Feeder\Core\Enums\IntegrationGrantStatus;
use Feeder\Core\Enums\IntegrationProvider;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\IntegrationClient;
use Feeder\Core\Models\IntegrationGrant;
use Feeder\Core\Models\IntegrationResellerCredential;
use Feeder\Core\Services\UuidService;
use Feeder\Core\Support\Integration\IntegrationDatabaseErrors;
use Feeder\Core\Support\Integration\IntegrationSecretHasher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BizBotGrantService
{
    public const DEFAULT_SCOPES = [
        'business:read',
        'eligibility:read',
        'catalog:read',
        'stock:read',
        'orders:write',
        'orders:read',
        'grant:read',
        'grant:revoke',
    ];

    public function __construct(
        private readonly BizBotGrantAuthorization $authorization,
        private readonly IntegrationResellerCredentialService $credentials,
        private readonly IntegrationAuditLogger $auditLogger,
        private readonly IntegrationWebhookEndpointService $webhookEndpoints,
    ) {}

    /**
     * @return array{grant: IntegrationGrant, grant_token: string}
     */
    public function exchange(
        IntegrationClient $client,
        string $apiKey,
        string $apiSecret,
        string $externalTenantId,
        ?string $requestId = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): array {
        if ($client->provider !== IntegrationProvider::BIZBOT && (string) $client->provider !== IntegrationProvider::BIZBOT->value) {
            throw ValidationException::withMessages([
                'client' => ['This client cannot exchange BizBot credentials.'],
            ]);
        }

        $environmentNamespace = (string) config('feeder.integration.environment_namespace', '');
        if ($environmentNamespace === '' || $client->environment_namespace !== $environmentNamespace) {
            throw ValidationException::withMessages([
                'environment' => ['Integration client environment does not match this Feeder environment.'],
            ]);
        }

        if (! $client->isActive()) {
            throw ValidationException::withMessages([
                'client' => ['The integration client is disabled.'],
            ]);
        }

        $credential = $this->credentials->authenticate($apiKey, $apiSecret);
        $company = $credential->company;
        if ($company === null || $company->trashed()) {
            throw ValidationException::withMessages([
                'api_key' => ['API credentials are invalid.'],
            ]);
        }

        $catalogPrincipal = $this->authorization->resolveCatalogPrincipal($company);
        $externalTenantId = $this->normalizeExternalTenantId($externalTenantId);
        if ($externalTenantId === null) {
            throw ValidationException::withMessages([
                'external_tenant_id' => ['external_tenant_id is required.'],
            ]);
        }

        $result = DB::transaction(function () use (
            $client,
            $company,
            $catalogPrincipal,
            $credential,
            $environmentNamespace,
            $externalTenantId,
        ) {
            $existing = IntegrationGrant::query()
                ->where('provider', IntegrationProvider::BIZBOT->value)
                ->where('environment_namespace', $environmentNamespace)
                ->where('company_id', $company->id)
                ->where('status', IntegrationGrantStatus::ACTIVE->value)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                throw ValidationException::withMessages([
                    'grant' => ['An active BizBot connection already exists for this company.'],
                ]);
            }

            $tenantTaken = IntegrationGrant::query()
                ->where('provider', IntegrationProvider::BIZBOT->value)
                ->where('environment_namespace', $environmentNamespace)
                ->where('external_tenant_id', $externalTenantId)
                ->where('status', IntegrationGrantStatus::ACTIVE->value)
                ->lockForUpdate()
                ->exists();

            if ($tenantTaken) {
                throw ValidationException::withMessages([
                    'external_tenant_id' => ['This BizBot business is already connected to a Feeder company.'],
                ]);
            }

            $token = 'igt_'.bin2hex(random_bytes(32));

            try {
                $grant = IntegrationGrant::query()->create([
                    'uuid' => 'ig_'.Str::lower(UuidService::generate(16)),
                    'provider' => IntegrationProvider::BIZBOT->value,
                    'integration_client_id' => $client->id,
                    'company_id' => $company->id,
                    'environment_namespace' => $environmentNamespace,
                    'authorized_by_user_id' => $credential->issued_by_user_id,
                    'catalog_principal_user_id' => $catalogPrincipal->id,
                    'external_tenant_id' => $externalTenantId,
                    'grant_token_hash' => IntegrationSecretHasher::hashGrantToken($token),
                    'scopes' => self::DEFAULT_SCOPES,
                    'status' => IntegrationGrantStatus::ACTIVE->value,
                    'active_company_guard' => $company->id,
                    'authorized_at' => now(),
                ]);
            } catch (QueryException $exception) {
                if (! IntegrationDatabaseErrors::isUniqueViolation($exception)) {
                    throw $exception;
                }

                throw ValidationException::withMessages([
                    'grant' => ['An active BizBot connection already exists for this company.'],
                ]);
            }

            return [
                'grant' => $grant->fresh(['company', 'client']),
                'grant_token' => $token,
            ];
        });

        $this->webhookEndpoints->ensureForGrant($result['grant'], $client);

        $this->auditLogger->record(
            IntegrationAuditEventType::CREDENTIALS_EXCHANGED,
            IntegrationProvider::BIZBOT,
            clientId: (int) $client->id,
            grantId: (int) $result['grant']->id,
            companyId: (int) $company->id,
            requestId: $requestId,
            ip: $ip,
            userAgent: $userAgent,
            meta: [
                'grant_uuid' => $result['grant']->uuid,
                'company_uuid' => $company->uuid,
                'external_tenant_id' => $externalTenantId,
            ],
        );

        return $result;
    }

    public function revokeByFeederUser(
        \Feeder\Core\Models\User $actor,
        ?string $reason = null,
        ?string $requestId = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): IntegrationGrant {
        $context = $this->authorization->assertCanManage($actor);
        $company = $context['company'];
        $environmentNamespace = (string) config('feeder.integration.environment_namespace', '');

        $grant = DB::transaction(function () use ($actor, $company, $environmentNamespace, $reason) {
            $existing = IntegrationGrant::query()
                ->where('provider', IntegrationProvider::BIZBOT->value)
                ->where('environment_namespace', $environmentNamespace)
                ->where('company_id', $company->id)
                ->where('status', IntegrationGrantStatus::ACTIVE->value)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                throw ValidationException::withMessages([
                    'grant' => ['No active BizBot grant exists for this company.'],
                ]);
            }

            $existing->forceFill([
                'status' => IntegrationGrantStatus::REVOKED->value,
                'active_company_guard' => null,
                'revoked_at' => now(),
                'revoked_by_user_id' => $actor->id,
                'revocation_reason' => $reason !== null ? substr($reason, 0, 255) : null,
                'revoked_by_actor' => 'feeder_user',
            ])->save();

            return $existing->fresh();
        });

        $this->auditLogger->record(
            IntegrationAuditEventType::GRANT_REVOKED,
            IntegrationProvider::BIZBOT,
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

    public function findActiveForCompany(Company $company): ?IntegrationGrant
    {
        $environmentNamespace = (string) config('feeder.integration.environment_namespace', '');

        return IntegrationGrant::query()
            ->where('provider', IntegrationProvider::BIZBOT->value)
            ->where('environment_namespace', $environmentNamespace)
            ->where('company_id', $company->id)
            ->where('status', IntegrationGrantStatus::ACTIVE->value)
            ->first();
    }

    private function normalizeExternalTenantId(string $externalTenantId): ?string
    {
        $trimmed = trim($externalTenantId);

        return $trimmed === '' ? null : substr($trimmed, 0, 191);
    }
}
