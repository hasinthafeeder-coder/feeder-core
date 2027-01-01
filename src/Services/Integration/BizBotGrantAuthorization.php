<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Models\Company;
use Feeder\Core\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Session-side authorization for Feeder users managing BizBot credentials.
 *
 * Company owner OR integrations.bizbot.manage. Sellora permissions stay separate.
 */
class BizBotGrantAuthorization
{
    public const PERMISSION_MANAGE = 'integrations.bizbot.manage';

    public const PERMISSION_VIEW = 'integrations.bizbot.view';

    public function __construct(
        private readonly SelloraGrantAuthorization $resellerAuthorization,
    ) {}

    /**
     * @return array{user: User, company: Company}
     */
    public function assertCanManage(User $actor): array
    {
        $context = $this->resellerAuthorization->assertActiveResellerMembership($actor);

        if (! $this->resellerAuthorization->isCompanyOwner($actor, $context['company'])
            && ! $actor->hasPermission(self::PERMISSION_MANAGE)
        ) {
            throw ValidationException::withMessages([
                'authorization' => ['You are not authorized to manage the BizBot integration for this company.'],
            ]);
        }

        return $context;
    }

    /**
     * @return array{user: User, company: Company}
     */
    public function assertCanView(User $actor): array
    {
        $context = $this->resellerAuthorization->assertActiveResellerMembership($actor);

        if (! $this->resellerAuthorization->isCompanyOwner($actor, $context['company'])
            && ! $actor->hasPermission(self::PERMISSION_VIEW)
            && ! $actor->hasPermission(self::PERMISSION_MANAGE)
        ) {
            throw ValidationException::withMessages([
                'authorization' => ['You are not authorized to view the BizBot integration for this company.'],
            ]);
        }

        return $context;
    }

    public function resolveCatalogPrincipal(Company $company): User
    {
        return $this->resellerAuthorization->resolveCatalogPrincipal($company);
    }
}
