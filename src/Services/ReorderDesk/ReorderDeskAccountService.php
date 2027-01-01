<?php

namespace Feeder\Core\Services\ReorderDesk;

use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\ReorderDeskAccount;
use Feeder\Core\Models\Role;
use Feeder\Core\Models\User;
use Feeder\Core\Models\UserProfile;
use Feeder\Core\Services\UuidService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ReorderDeskAccountService
{
    private const LIST_PER_PAGE = 15;

    public function __construct(
        private readonly ReorderDeskAccess $access,
        private readonly PermissionService $permissionService,
    ) {}

    public function paginateForSupplier(
        User $actor,
        ?string $search = null,
        ?string $statusFilter = null,
    ): LengthAwarePaginator {
        $this->assertActorCan($actor, ReorderDeskAccess::PERMISSION_USERS_VIEW);
        $this->access->assertCanManage($actor);

        $query = $this->accountQueryForParent((int) $actor->id)
            ->with(['user.profile', 'products'])
            ->orderByDesc('reorder_desk_accounts.id');

        $search = is_string($search) ? trim($search) : '';
        if ($search !== '') {
            $query->whereHas('user', function (Builder $userQuery) use ($search): void {
                $userQuery->where('phone', 'like', '%'.$search.'%')
                    ->orWhereHas('profile', function (Builder $profileQuery) use ($search): void {
                        $profileQuery->where('first_name', 'like', '%'.$search.'%')
                            ->orWhere('last_name', 'like', '%'.$search.'%');
                    });
            });
        }

        if ($statusFilter === 'active') {
            $query->whereHas('user', fn (Builder $userQuery) => $userQuery->where('status', UserStatus::ACTIVE->value));
        } elseif ($statusFilter === 'inactive') {
            $query->whereHas('user', fn (Builder $userQuery) => $userQuery->where('status', UserStatus::SUSPENDED->value));
        }

        return $query->paginate(self::LIST_PER_PAGE)->withQueryString();
    }

    public function findForManagement(User $actor, string $userUuid): ReorderDeskAccount
    {
        $this->assertActorCan($actor, ReorderDeskAccess::PERMISSION_USERS_VIEW);
        $this->access->assertCanManage($actor);

        $account = $this->accountQueryForParent((int) $actor->id)
            ->whereHas('user', fn (Builder $userQuery) => $userQuery->where('uuid', $userUuid))
            ->with(['user.profile', 'products'])
            ->first();

        if ($account === null) {
            throw (new ModelNotFoundException)->setModel(ReorderDeskAccount::class, [$userUuid]);
        }

        return $account;
    }

    /**
     * @return list<Product>
     */
    public function assignableProducts(User $actor): array
    {
        $this->access->assertCanManage($actor);

        return Product::query()
            ->where('supplier_id', (int) $actor->id)
            ->orderBy('name')
            ->get()
            ->all();
    }

    /**
     * @param  array{
     *     first_name: string,
     *     last_name: string,
     *     phone: string,
     *     password: string,
     *     product_uuids: list<string>
     * }  $data
     */
    public function create(User $actor, array $data): ReorderDeskAccount
    {
        $this->assertActorCan($actor, ReorderDeskAccess::PERMISSION_USERS_CREATE);
        $this->access->assertCanManage($actor);

        $phone = $this->normalizeRequiredString($data['phone'] ?? null, 'phone');
        $firstName = $this->normalizeRequiredString($data['first_name'] ?? null, 'first_name');
        $lastName = $this->normalizeRequiredString($data['last_name'] ?? null, 'last_name');
        $password = $this->normalizeRequiredString($data['password'] ?? null, 'password');
        $productIds = $this->resolveOwnedProductIds($actor, $data['product_uuids'] ?? []);

        $this->assertPhoneAvailable($phone);

        $role = $this->resolveDeskRole();
        $email = $this->access->generatedEmail($phone);

        return DB::transaction(function () use ($actor, $phone, $email, $password, $role, $firstName, $lastName, $productIds): ReorderDeskAccount {
            $user = User::query()->create([
                'uuid' => UuidService::generate(),
                'company_id' => (int) $actor->company_id,
                'role_id' => $role->id,
                'email' => $email,
                'phone' => $phone,
                'password' => Hash::make($password),
                'user_type' => UserType::EMPLOYEE->value,
                'status' => UserStatus::ACTIVE->value,
                'phone_verified_at' => now(),
                'is_master_reseller' => false,
            ]);

            UserProfile::query()->create([
                'uuid' => UuidService::generate(),
                'user_id' => $user->id,
                'first_name' => $firstName,
                'last_name' => $lastName,
            ]);

            $account = ReorderDeskAccount::query()->create([
                'uuid' => UuidService::generate(),
                'user_id' => $user->id,
                'parent_supplier_user_id' => (int) $actor->id,
                'company_id' => (int) $actor->company_id,
            ]);

            $account->products()->sync($productIds);
            $this->permissionService->forgetCache($user);

            return $account->fresh(['user.profile', 'products']);
        });
    }

    /**
     * @param  array{
     *     first_name?: string,
     *     last_name?: string,
     *     phone?: string,
     *     password?: string|null,
     *     product_uuids?: list<string>
     * }  $data
     */
    public function update(User $actor, ReorderDeskAccount $account, array $data): ReorderDeskAccount
    {
        $this->assertActorCan($actor, ReorderDeskAccess::PERMISSION_USERS_UPDATE);
        $managed = $this->resolveManagedAccount($actor, $account);
        $user = $managed->user;

        $firstName = array_key_exists('first_name', $data)
            ? $this->normalizeRequiredString($data['first_name'], 'first_name')
            : null;
        $lastName = array_key_exists('last_name', $data)
            ? $this->normalizeRequiredString($data['last_name'], 'last_name')
            : null;
        $phone = array_key_exists('phone', $data)
            ? $this->normalizeRequiredString($data['phone'], 'phone')
            : null;
        $password = array_key_exists('password', $data) && $data['password'] !== null && $data['password'] !== ''
            ? $this->normalizeRequiredString($data['password'], 'password')
            : null;

        if ($phone !== null) {
            $this->assertPhoneAvailable($phone, (int) $user->id);
        }

        $productIds = array_key_exists('product_uuids', $data)
            ? $this->resolveOwnedProductIds($actor, $data['product_uuids'] ?? [])
            : null;

        return DB::transaction(function () use ($managed, $user, $firstName, $lastName, $phone, $password, $productIds): ReorderDeskAccount {
            if ($phone !== null) {
                $user->phone = $phone;
                $user->email = $this->access->generatedEmail($phone);
            }

            if ($password !== null) {
                $user->password = Hash::make($password);
            }

            $user->save();

            $profile = $user->profile ?? new UserProfile;
            if ($profile->user_id === null) {
                $profile->uuid = UuidService::generate();
                $profile->user_id = $user->id;
            }
            if ($firstName !== null) {
                $profile->first_name = $firstName;
            }
            if ($lastName !== null) {
                $profile->last_name = $lastName;
            }
            $profile->save();

            if ($productIds !== null) {
                $managed->products()->sync($productIds);
            }

            return $managed->fresh(['user.profile', 'products']);
        });
    }

    public function deactivate(User $actor, ReorderDeskAccount $account): ReorderDeskAccount
    {
        $this->assertActorCan($actor, ReorderDeskAccess::PERMISSION_USERS_DEACTIVATE);
        $managed = $this->resolveManagedAccount($actor, $account);
        $managed->user->status = UserStatus::SUSPENDED;
        $managed->user->save();

        return $managed->fresh(['user.profile', 'products']);
    }

    public function activate(User $actor, ReorderDeskAccount $account): ReorderDeskAccount
    {
        $this->assertActorCan($actor, ReorderDeskAccess::PERMISSION_USERS_ACTIVATE);
        $managed = $this->resolveManagedAccount($actor, $account);
        $managed->user->status = UserStatus::ACTIVE;
        $managed->user->save();

        return $managed->fresh(['user.profile', 'products']);
    }

    private function resolveManagedAccount(User $actor, ReorderDeskAccount $account): ReorderDeskAccount
    {
        $this->access->assertCanManage($actor);

        $managed = $this->accountQueryForParent((int) $actor->id)
            ->where('reorder_desk_accounts.id', $account->id)
            ->with(['user.profile', 'products'])
            ->first();

        if ($managed === null) {
            throw (new ModelNotFoundException)->setModel(ReorderDeskAccount::class, [$account->uuid]);
        }

        return $managed;
    }

    private function accountQueryForParent(int $parentSupplierUserId): Builder
    {
        return ReorderDeskAccount::query()
            ->where('parent_supplier_user_id', $parentSupplierUserId);
    }

    /**
     * @param  list<string>  $productUuids
     * @return list<int>
     */
    private function resolveOwnedProductIds(User $actor, array $productUuids): array
    {
        $uuids = array_values(array_unique(array_filter(array_map(
            static fn ($uuid) => is_string($uuid) ? trim($uuid) : '',
            $productUuids,
        ))));

        if ($uuids === []) {
            throw ValidationException::withMessages([
                'product_uuids' => ['Select at least one product.'],
            ]);
        }

        $products = Product::query()
            ->where('supplier_id', (int) $actor->id)
            ->whereIn('uuid', $uuids)
            ->get();

        if ($products->count() !== count($uuids)) {
            throw ValidationException::withMessages([
                'product_uuids' => ['One or more selected products are invalid.'],
            ]);
        }

        return $products->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function resolveDeskRole(): Role
    {
        $role = Role::query()
            ->where('slug', ReorderDeskAccess::ROLE_SLUG)
            ->whereNull('deleted_at')
            ->whereHas('portal', fn (Builder $query) => $query->where('code', PortalCode::SUPPLIER->value))
            ->first();

        if ($role === null) {
            throw ValidationException::withMessages([
                'role' => ['The Reorder Desk role is not configured.'],
            ]);
        }

        return $role;
    }

    private function assertPhoneAvailable(string $phone, ?int $ignoreUserId = null): void
    {
        $query = User::query()->where('phone', $phone)->whereNull('deleted_at');
        if ($ignoreUserId !== null) {
            $query->where('id', '!=', $ignoreUserId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'phone' => ['This phone number is already registered.'],
            ]);
        }

        $email = $this->access->generatedEmail($phone);
        $emailQuery = User::query()->where('email', $email);
        if ($ignoreUserId !== null) {
            $emailQuery->where('id', '!=', $ignoreUserId);
        }

        if ($emailQuery->exists()) {
            throw ValidationException::withMessages([
                'phone' => ['This phone number is already registered.'],
            ]);
        }
    }

    private function assertActorCan(User $actor, string $permission): void
    {
        if (! $this->permissionService->hasPermission($actor, $permission)) {
            throw new AuthorizationException('You do not have permission to manage Reorder Desk users.');
        }
    }

    private function normalizeRequiredString(mixed $value, string $field): string
    {
        $normalized = is_string($value) ? trim($value) : '';

        if ($normalized === '') {
            throw ValidationException::withMessages([
                $field => ['The '.$field.' field is required.'],
            ]);
        }

        return $normalized;
    }
}
