<?php

namespace Feeder\Core\Services\ResellerRank;

use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\User;

class ResellerRankAccessService
{
    public function canViewCompanyRank(?User $actor): bool
    {
        if (! $actor instanceof User) {
            return false;
        }

        $actor->loadMissing('company.portal');
        $company = $actor->company;

        if (! $company instanceof Company || ! $company->isResellerCompany()) {
            return false;
        }

        $userType = $actor->user_type instanceof UserType
            ? $actor->user_type->value
            : (string) $actor->user_type;

        return $userType === UserType::OWNER->value
            && $company->isOwnedBy($actor);
    }
}
