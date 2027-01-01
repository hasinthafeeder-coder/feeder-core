<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\IntegrationAuditEventType;
use Feeder\Core\Enums\IntegrationProvider;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\IntegrationResellerCredential;
use Feeder\Core\Models\User;
use Feeder\Core\Services\UuidService;
use Feeder\Core\Support\Integration\IntegrationSecretHasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IntegrationResellerCredentialService
{
    public function __construct(
        private readonly BizBotGrantAuthorization $authorization,
        private readonly IntegrationAuditLogger $auditLogger,
    ) {}

    /**
     * @return array{credential: IntegrationResellerCredential, api_key: string, api_secret: string}
     */
    public function issue(User $actor, ?string $requestId = null, ?string $ip = null, ?string $userAgent = null): array
    {
        $context = $this->authorization->assertCanManage($actor);
        $company = $context['company'];

        $existing = $this->findActiveForCompany($company);
        if ($existing !== null) {
            throw ValidationException::withMessages([
                'credentials' => ['An active BizBot API key already exists. Rotate or revoke it first.'],
            ]);
        }

        $apiKey = 'fbk_'.bin2hex(random_bytes(16));
        $apiSecret = 'fbs_'.bin2hex(random_bytes(32));

        $credential = IntegrationResellerCredential::query()->create([
            'uuid' => 'irc_'.Str::lower(UuidService::generate(16)),
            'provider' => IntegrationProvider::BIZBOT->value,
            'company_id' => $company->id,
            'issued_by_user_id' => $actor->id,
            'api_key' => $apiKey,
            'secret_hash' => IntegrationSecretHasher::hashSecret($apiSecret),
            'status' => 'active',
            'active_company_guard' => $company->id,
            'issued_at' => now(),
        ]);

        $this->auditLogger->record(
            IntegrationAuditEventType::CREDENTIALS_ISSUED,
            IntegrationProvider::BIZBOT,
            companyId: (int) $company->id,
            actorUserId: (int) $actor->id,
            requestId: $requestId,
            ip: $ip,
            userAgent: $userAgent,
            meta: [
                'credential_uuid' => $credential->uuid,
                'api_key' => $apiKey,
            ],
        );

        return [
            'credential' => $credential,
            'api_key' => $apiKey,
            'api_secret' => $apiSecret,
        ];
    }

    /**
     * @return array{credential: IntegrationResellerCredential, api_key: string, api_secret: string}
     */
    public function rotate(User $actor, ?string $requestId = null, ?string $ip = null, ?string $userAgent = null): array
    {
        $context = $this->authorization->assertCanManage($actor);
        $company = $context['company'];

        $result = DB::transaction(function () use ($actor, $company) {
            $existing = IntegrationResellerCredential::query()
                ->where('provider', IntegrationProvider::BIZBOT->value)
                ->where('company_id', $company->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                throw ValidationException::withMessages([
                    'credentials' => ['No active BizBot API key exists for this company.'],
                ]);
            }

            $apiSecret = 'fbs_'.bin2hex(random_bytes(32));
            $existing->forceFill([
                'secret_hash' => IntegrationSecretHasher::hashSecret($apiSecret),
                'issued_by_user_id' => $actor->id,
                'rotated_at' => now(),
            ])->save();

            return [
                'credential' => $existing->fresh(),
                'api_key' => (string) $existing->api_key,
                'api_secret' => $apiSecret,
            ];
        });

        $this->auditLogger->record(
            IntegrationAuditEventType::CREDENTIALS_ROTATED,
            IntegrationProvider::BIZBOT,
            companyId: (int) $company->id,
            actorUserId: (int) $actor->id,
            requestId: $requestId,
            ip: $ip,
            userAgent: $userAgent,
            meta: [
                'credential_uuid' => $result['credential']->uuid,
                'api_key' => $result['api_key'],
            ],
        );

        return $result;
    }

    public function revoke(User $actor, ?string $requestId = null, ?string $ip = null, ?string $userAgent = null): IntegrationResellerCredential
    {
        $context = $this->authorization->assertCanManage($actor);
        $company = $context['company'];

        $credential = DB::transaction(function () use ($company) {
            $existing = IntegrationResellerCredential::query()
                ->where('provider', IntegrationProvider::BIZBOT->value)
                ->where('company_id', $company->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                throw ValidationException::withMessages([
                    'credentials' => ['No active BizBot API key exists for this company.'],
                ]);
            }

            $existing->forceFill([
                'status' => 'revoked',
                'active_company_guard' => null,
                'revoked_at' => now(),
            ])->save();

            return $existing->fresh();
        });

        $this->auditLogger->record(
            IntegrationAuditEventType::CREDENTIALS_REVOKED,
            IntegrationProvider::BIZBOT,
            companyId: (int) $company->id,
            actorUserId: (int) $actor->id,
            requestId: $requestId,
            ip: $ip,
            userAgent: $userAgent,
            meta: [
                'credential_uuid' => $credential->uuid,
            ],
        );

        return $credential;
    }

    public function findActiveForCompany(Company $company): ?IntegrationResellerCredential
    {
        return IntegrationResellerCredential::query()
            ->where('provider', IntegrationProvider::BIZBOT->value)
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->first();
    }

    public function authenticate(string $apiKey, string $apiSecret): IntegrationResellerCredential
    {
        $credential = IntegrationResellerCredential::query()
            ->with('company')
            ->where('api_key', $apiKey)
            ->where('provider', IntegrationProvider::BIZBOT->value)
            ->first();

        if ($credential === null || ! $credential->isActive()) {
            throw ValidationException::withMessages([
                'api_key' => ['API credentials are invalid.'],
            ]);
        }

        if (! IntegrationSecretHasher::verifySecret($apiSecret, (string) $credential->secret_hash)) {
            throw ValidationException::withMessages([
                'api_key' => ['API credentials are invalid.'],
            ]);
        }

        return $credential;
    }
}
