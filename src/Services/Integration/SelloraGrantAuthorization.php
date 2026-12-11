<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Session-side authorization for Feeder users managing Sellora grants.
 *
 * Approved rule: company owner OR explicit integrations.sellora.manage permission.
 * Company membership alone is insufficient.
 */
class SelloraGrantAuthorization
{
    public const PERMISSION_MANAGE = 'integrations.sellora.manage';

    public const PERMISSION_VIEW = 'integrations.sellora.view';

    /**
     * @return array{user: User, company: Company}
     */
    public function assertCanManage(User $actor): array
    {
        $context = $this->assertActiveResellerMembership($actor);

        if (! $this->isCompanyOwner($actor, $context['company'])
            && ! $actor->hasPermission(self::PERMISSION_MANAGE)
        ) {
            throw ValidationException::withMessages([
                'authorization' => ['You are not authorized to manage the Sellora integration for this company.'],
            ]);
        }

        return $context;
    }

    /**
     * @return array{user: User, company: Company}
     */
    public function assertCanView(User $actor): array
    {
        $context = $this->assertActiveResellerMembership($actor);

        if (! $this->isCompanyOwner($actor, $context['company'])
            && ! $actor->hasPermission(self::PERMISSION_VIEW)
            && ! $actor->hasPermission(self::PERMISSION_MANAGE)
        ) {
            throw ValidationException::withMessages([
                'authorization' => ['You are not authorized to view the Sellora integration for this company.'],
            ]);
        }

        return $context;
    }

    /**
     * @return array{user: User, company: Company}
     */
    public function assertActiveResellerMembership(User $actor): array
    {
        $actor->loadMissing(['company.portal']);

        $status = $actor->status instanceof UserStatus
            ? $actor->status
            : UserStatus::tryFrom((string) $actor->status);

        if ($status !== UserStatus::ACTIVE) {
            throw ValidationException::withMessages([
                'user' => ['Your account is not active.'],
            ]);
        }

        $company = $actor->company;

        if ($company === null || $company->trashed()) {
            throw ValidationException::withMessages([
                'company' => ['No company is associated with your account.'],
            ]);
        }

        if (! $company->isResellerCompany()) {
            throw ValidationException::withMessages([
                'company' => ['Sellora integration is only available for reseller companies.'],
            ]);
        }

        $companyStatus = $company->status instanceof CompanyStatus
            ? $company->status
            : CompanyStatus::tryFrom((string) $company->status);

        if ($companyStatus !== CompanyStatus::ACTIVE) {
            throw ValidationException::withMessages([
                'company' => ['The reseller company is not active.'],
            ]);
        }

        return [
            'user' => $actor,
            'company' => $company,
        ];
    }

    public function isCompanyOwner(User $actor, Company $company): bool
    {
        return $company->owner_user_id !== null
            && (int) $company->owner_user_id === (int) $actor->id;
    }

    /**
     * Catalog principal defaults to verified companies.owner_user_id.
     */
    public function resolveCatalogPrincipal(Company $company): User
    {
        if ($company->owner_user_id === null) {
            throw ValidationException::withMessages([
                'company' => ['Company owner is not set; cannot establish a catalog principal.'],
            ]);
        }

        $owner = User::query()->find((int) $company->owner_user_id);

        if ($owner === null || $owner->trashed()) {
            throw ValidationException::withMessages([
                'company' => ['Company owner account is missing.'],
            ]);
        }

        if ((int) $owner->company_id !== (int) $company->id) {
            throw ValidationException::withMessages([
                'company' => ['Company owner does not belong to this company.'],
            ]);
        }

        return $owner;
    }
}
