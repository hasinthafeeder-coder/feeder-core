<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\IntegrationClientStatus;
use Feeder\Core\Enums\IntegrationGrantStatus;
use Feeder\Core\Enums\SelloraEligibilityReasonCode;
use Feeder\Core\Enums\SelloraEligibilityStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\IntegrationClient;
use Feeder\Core\Models\IntegrationGrant;
use Feeder\Core\Models\User;

/**
 * Conservative eligibility evaluator.
 *
 * Until a verified Feeder package/entitlement source exists, commercial status
 * remains requires_review with PACKAGE_ENTITLEMENT_UNAVAILABLE.
 */
class SelloraEligibilityService
{
    /**
     * @return array{
     *     provider: string,
     *     status: string,
     *     reason_codes: list<string>,
     *     evaluated_at: string,
     *     environment_namespace: string,
     *     company_uuid: string|null,
     *     hints: array{package_entitlement: string, connection_state: string}
     * }
     */
    public function evaluate(IntegrationClient $client, IntegrationGrant $grant): array
    {
        $reasonCodes = [];
        $connectionState = 'connected';

        $expectedNamespace = (string) config('feeder.integration.environment_namespace', '');
        if ($expectedNamespace !== '' && $grant->environment_namespace !== $expectedNamespace) {
            $reasonCodes[] = SelloraEligibilityReasonCode::ENVIRONMENT_MISMATCH->value;
            $connectionState = 'environment_mismatch';
        }

        $clientStatus = $client->status instanceof IntegrationClientStatus
            ? $client->status
            : IntegrationClientStatus::tryFrom((string) $client->status);

        if ($clientStatus !== IntegrationClientStatus::ACTIVE) {
            $reasonCodes[] = SelloraEligibilityReasonCode::CLIENT_DISABLED->value;
            $connectionState = 'client_disabled';
        }

        $grantStatus = $grant->status instanceof IntegrationGrantStatus
            ? $grant->status
            : IntegrationGrantStatus::tryFrom((string) $grant->status);

        if ($grantStatus === IntegrationGrantStatus::REVOKED) {
            $reasonCodes[] = SelloraEligibilityReasonCode::GRANT_REVOKED->value;
            $connectionState = 'grant_revoked';
        } elseif ($grantStatus === IntegrationGrantStatus::EXPIRED
            || ($grant->expires_at !== null && $grant->expires_at->isPast())
        ) {
            $reasonCodes[] = SelloraEligibilityReasonCode::GRANT_EXPIRED->value;
            $connectionState = 'grant_expired';
        } elseif ($grantStatus !== IntegrationGrantStatus::ACTIVE) {
            $reasonCodes[] = SelloraEligibilityReasonCode::GRANT_MISSING->value;
            $connectionState = 'grant_inactive';
        }

        $grant->loadMissing(['company.portal', 'catalogPrincipal']);
        $company = $grant->company;

        if ($company === null || $company->trashed()) {
            $reasonCodes[] = SelloraEligibilityReasonCode::COMPANY_NOT_FOUND->value;
            $connectionState = 'company_missing';
        } else {
            if (! $company->isResellerCompany()) {
                $reasonCodes[] = SelloraEligibilityReasonCode::COMPANY_NOT_RESELLER->value;
                $connectionState = 'company_not_reseller';
            }

            $companyStatus = $company->status instanceof CompanyStatus
                ? $company->status
                : CompanyStatus::tryFrom((string) $company->status);

            if ($companyStatus !== CompanyStatus::ACTIVE) {
                $reasonCodes[] = SelloraEligibilityReasonCode::COMPANY_NOT_ACTIVE->value;
                $connectionState = 'company_not_active';
            }
        }

        $principal = $grant->catalogPrincipal;
        if ($principal === null) {
            $reasonCodes[] = SelloraEligibilityReasonCode::CATALOG_PRINCIPAL_MISSING->value;
        } else {
            $principalStatus = $principal->status instanceof UserStatus
                ? $principal->status
                : UserStatus::tryFrom((string) $principal->status);

            if ($principalStatus !== UserStatus::ACTIVE) {
                $reasonCodes[] = SelloraEligibilityReasonCode::USER_NOT_ACTIVE->value;
            }
        }

        // Approved Phase 2B policy: no fabricated package entitlement.
        $reasonCodes[] = SelloraEligibilityReasonCode::PACKAGE_ENTITLEMENT_UNAVAILABLE->value;

        $hardDeny = array_intersect($reasonCodes, [
            SelloraEligibilityReasonCode::COMPANY_NOT_FOUND->value,
            SelloraEligibilityReasonCode::COMPANY_NOT_RESELLER->value,
            SelloraEligibilityReasonCode::COMPANY_NOT_ACTIVE->value,
            SelloraEligibilityReasonCode::GRANT_REVOKED->value,
            SelloraEligibilityReasonCode::GRANT_EXPIRED->value,
            SelloraEligibilityReasonCode::GRANT_MISSING->value,
            SelloraEligibilityReasonCode::CLIENT_DISABLED->value,
            SelloraEligibilityReasonCode::ENVIRONMENT_MISMATCH->value,
            SelloraEligibilityReasonCode::FEATURE_DISABLED->value,
        ]);

        if ($hardDeny !== []) {
            $status = SelloraEligibilityStatus::INELIGIBLE;
        } else {
            $status = SelloraEligibilityStatus::REQUIRES_REVIEW;
        }

        if ((bool) config('feeder.integration.feature_disabled', false)) {
            $reasonCodes[] = SelloraEligibilityReasonCode::FEATURE_DISABLED->value;
            $status = SelloraEligibilityStatus::INELIGIBLE;
            $connectionState = 'feature_disabled';
        }

        return [
            'provider' => $grant->providerValue(),
            'status' => $status->value,
            'reason_codes' => array_values(array_unique($reasonCodes)),
            'evaluated_at' => now()->utc()->toIso8601String(),
            'environment_namespace' => $grant->environment_namespace,
            'company_uuid' => $company?->uuid,
            'hints' => [
                'package_entitlement' => 'unavailable',
                'connection_state' => $connectionState,
            ],
        ];
    }
}
