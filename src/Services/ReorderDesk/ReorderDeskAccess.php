<?php

namespace Feeder\Core\Services\ReorderDesk;

use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\ReorderDeskAccount;
use Feeder\Core\Models\User;
use Illuminate\Validation\ValidationException;

class ReorderDeskAccess
{
    public const ROLE_SLUG = 'reorder-desk';

    public const PERMISSION_VIEW = 'reorder-desk.view';

    public const PERMISSION_CREATE = 'reorder-desk.create';

    public const PERMISSION_USERS_VIEW = 'reorder-desk-users.view';

    public const PERMISSION_USERS_CREATE = 'reorder-desk-users.create';

    public const PERMISSION_USERS_UPDATE = 'reorder-desk-users.update';

    public const PERMISSION_USERS_ACTIVATE = 'reorder-desk-users.activate';

    public const PERMISSION_USERS_DEACTIVATE = 'reorder-desk-users.deactivate';

    public function isDeskUser(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        $user->loadMissing('reorderDeskAccount');

        return $user->reorderDeskAccount !== null;
    }

    public function accountFor(User $user): ReorderDeskAccount
    {
        $user->loadMissing(['reorderDeskAccount.products', 'reorderDeskAccount.parentSupplier.company', 'company']);

        $account = $user->reorderDeskAccount;

        if ($account === null) {
            throw ValidationException::withMessages([
                'account' => ['This account is not a Manufacturer Reorder Desk user.'],
            ]);
        }

        return $account;
    }

    public function assertActiveDeskUser(User $user): ReorderDeskAccount
    {
        $account = $this->accountFor($user);

        $status = $user->status instanceof UserStatus
            ? $user->status
            : UserStatus::tryFrom((string) $user->status);

        if ($status !== UserStatus::ACTIVE) {
            throw ValidationException::withMessages([
                'account' => ['This Reorder Desk account is inactive.'],
            ]);
        }

        if (! $user->hasPermission(self::PERMISSION_VIEW) && ! $user->hasPermission(self::PERMISSION_CREATE)) {
            throw ValidationException::withMessages([
                'account' => ['This account cannot access the Manufacturer Reorder Desk.'],
            ]);
        }

        return $account;
    }

    public function parentSupplierId(User $deskUser): int
    {
        return (int) $this->accountFor($deskUser)->parent_supplier_user_id;
    }

    /**
     * @return list<int>
     */
    public function assignedProductIds(User $deskUser): array
    {
        $account = $this->accountFor($deskUser);
        $account->loadMissing('products');

        return $account->products
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function assertCanManage(User $actor): void
    {
        $actor->loadMissing('company.portal');

        if ($this->isDeskUser($actor)) {
            throw ValidationException::withMessages([
                'account' => ['Reorder Desk users cannot manage other accounts.'],
            ]);
        }

        if ($actor->company === null || ! $actor->company->isSupplierCompany()) {
            throw ValidationException::withMessages([
                'account' => ['Only a supplier account can manage Reorder Desk users.'],
            ]);
        }

        $portal = $actor->company->portal?->code;
        $portalValue = $portal instanceof PortalCode ? $portal->value : (string) $portal;

        if ($portalValue !== PortalCode::SUPPLIER->value) {
            throw ValidationException::withMessages([
                'account' => ['Only a supplier account can manage Reorder Desk users.'],
            ]);
        }

        if (! $actor->company->isOwnedBy($actor)) {
            throw ValidationException::withMessages([
                'account' => ['Only the supplier owner can manage Reorder Desk users.'],
            ]);
        }
    }

    public function generatedEmail(string $phone): string
    {
        return sprintf('%s@reorder-desk.supplier.local', $phone);
    }

    public function isEmployeeType(User $user): bool
    {
        $type = $user->user_type instanceof UserType
            ? $user->user_type->value
            : (string) $user->user_type;

        return $type === UserType::EMPLOYEE->value;
    }
}
