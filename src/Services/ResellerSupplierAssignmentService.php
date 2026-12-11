<?php

namespace Feeder\Core\Services;

use Feeder\Core\Enums\CompanyClassification;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\ResellerSupplierAssignment;
use Feeder\Core\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ResellerSupplierAssignmentService
{
    public const SELECT_ALL = 'all';

    public function __construct(
        private readonly ResellerMarketAccessService $marketAccessService,
    ) {}

    /**
     * @return Collection<int, User>
     */
    public function listAssignedSuppliers(User $reseller): Collection
    {
        return $reseller->assignedSuppliers()
            ->with('company')
            ->orderBy('users.id')
            ->get();
    }

    /**
     * Active supplier owners that are not already assigned to this reseller.
     *
     * When $classification is provided, only suppliers with that company
     * classification are returned. Callers that omit it keep the prior
     * eligibility behaviour (used by internal tooling).
     *
     * @return Collection<int, User>
     */
    public function listAssignableSuppliers(User $reseller, ?CompanyClassification $classification = null): Collection
    {
        $allowedMarketIds = $this->resellerAllowedMarketIds($reseller);

        return $this->eligibleSupplierQuery($classification)
            ->whereNotIn('id', $this->assignedSupplierIdQuery($reseller))
            ->when(
                $allowedMarketIds !== [],
                fn (Builder $query) => $query->whereHas('company', function (Builder $companyQuery) use ($allowedMarketIds) {
                    $companyQuery->whereIn('operation_market_id', $allowedMarketIds);
                }),
                fn (Builder $query) => $query->whereRaw('1 = 0')
            )
            ->with('company.operationMarket')
            ->orderBy('users.id')
            ->get();
    }

    /**
     * Assign one eligible supplier, or every remaining eligible supplier.
     *
     * When $classification is provided, new assignments are restricted to
     * suppliers with that company classification. Omitting it preserves the
     * prior behaviour for internal callers (seeders, load-test harnesses).
     *
     * @return int Number of assignments created
     */
    public function assign(
        User $reseller,
        string $supplierKey,
        ?User $assignedBy = null,
        ?CompanyClassification $classification = null,
    ): int {
        $supplierKey = trim($supplierKey);

        if ($supplierKey === '') {
            throw ValidationException::withMessages([
                'supplier' => 'Please select a supplier.',
            ]);
        }

        if ($supplierKey === self::SELECT_ALL) {
            return $this->assignAll($reseller, $assignedBy, $classification);
        }

        $this->assignOne($reseller, $supplierKey, $assignedBy, $classification);

        return 1;
    }

    public function unassign(User $reseller, User $supplier): void
    {
        $deleted = ResellerSupplierAssignment::query()
            ->where('reseller_id', $reseller->id)
            ->where('supplier_id', $supplier->id)
            ->delete();

        if ($deleted === 0) {
            throw ValidationException::withMessages([
                'supplier' => 'This supplier is not assigned to the reseller.',
            ]);
        }
    }

    /**
     * Supplier user IDs assigned to the reseller.
     * Intended for later product availability queries:
     * Product::query()->where('status', ACTIVE)->forReseller($reseller->id)
     *
     * @return Collection<int, int>
     */
    public function assignedSupplierIds(User $reseller): Collection
    {
        return $this->assignedSupplierIdQuery($reseller)->pluck('supplier_id');
    }

    public function isSupplierAssigned(int $resellerId, int $supplierId): bool
    {
        return ResellerSupplierAssignment::query()
            ->where('reseller_id', $resellerId)
            ->where('supplier_id', $supplierId)
            ->exists();
    }

    protected function assignOne(
        User $reseller,
        string $supplierUuid,
        ?User $assignedBy,
        ?CompanyClassification $classification = null,
    ): ResellerSupplierAssignment {
        $supplier = $this->eligibleSupplierQuery($classification)
            ->where('uuid', $supplierUuid)
            ->first();

        if (! $supplier) {
            throw ValidationException::withMessages([
                'supplier' => 'The selected supplier is not available for assignment.',
            ]);
        }

        if ($supplier->id === $reseller->id) {
            throw ValidationException::withMessages([
                'supplier' => 'A reseller cannot be assigned as their own supplier.',
            ]);
        }

        $this->assertSupplierMarketAccess($reseller, $supplier);
        $this->assertSupplierClassification($supplier, $classification);

        try {
            return ResellerSupplierAssignment::query()->create([
                'reseller_id' => $reseller->id,
                'supplier_id' => $supplier->id,
                'assigned_by' => $assignedBy?->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'supplier' => 'This supplier is already assigned to the reseller.',
            ]);
        }
    }

    protected function assignAll(
        User $reseller,
        ?User $assignedBy,
        ?CompanyClassification $classification = null,
    ): int {
        $suppliers = $this->listAssignableSuppliers($reseller, $classification)
            ->reject(fn (User $supplier) => $supplier->id === $reseller->id);

        if ($suppliers->isEmpty()) {
            return 0;
        }

        $now = now();

        $rows = $suppliers->map(fn (User $supplier) => [
            'uuid' => (string) Str::uuid(),
            'reseller_id' => $reseller->id,
            'supplier_id' => $supplier->id,
            'assigned_by' => $assignedBy?->id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        return DB::transaction(function () use ($rows): int {
            ResellerSupplierAssignment::query()->insertOrIgnore($rows);

            return count($rows);
        });
    }

    public function isActiveSupplierAccount(int $supplierId): bool
    {
        if ($supplierId <= 0) {
            return false;
        }

        return $this->eligibleSupplierQuery()->whereKey($supplierId)->exists();
    }

    /**
     * @param  list<int>  $supplierIds
     * @return list<int>
     */
    public function activeSupplierIds(array $supplierIds): array
    {
        $supplierIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $supplierIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($supplierIds === []) {
            return [];
        }

        return $this->eligibleSupplierQuery()
            ->whereIn('id', $supplierIds)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    protected function eligibleSupplierQuery(?CompanyClassification $classification = null): Builder
    {
        return User::query()
            ->where('user_type', UserType::OWNER->value)
            ->where('status', UserStatus::ACTIVE->value)
            ->whereHas('company', function (Builder $query) use ($classification) {
                $query->where('status', CompanyStatus::ACTIVE->value)
                    ->whereHas('portal', function (Builder $portalQuery) {
                        $portalQuery->where('code', PortalCode::SUPPLIER->value);
                    });

                if ($classification !== null) {
                    $query->where('company_classification', $classification->value);
                }
            });
    }

    protected function assignedSupplierIdQuery(User $reseller): Builder
    {
        return ResellerSupplierAssignment::query()
            ->select('supplier_id')
            ->where('reseller_id', $reseller->id);
    }

    protected function assertSupplierMarketAccess(User $reseller, User $supplier): void
    {
        $resellerCompany = $this->resolveResellerCompany($reseller);
        $supplierCompany = $supplier->company;

        if (! $supplierCompany || $supplierCompany->operation_market_id === null) {
            throw ValidationException::withMessages([
                'supplier' => 'The selected supplier does not have an operation market configured.',
            ]);
        }

        if (! $this->marketAccessService->hasMarketAccess($resellerCompany, (int) $supplierCompany->operation_market_id)) {
            throw ValidationException::withMessages([
                'supplier' => 'This supplier cannot be assigned because the reseller does not have access to the supplier operation market.',
            ]);
        }
    }

    protected function assertSupplierClassification(User $supplier, ?CompanyClassification $classification): void
    {
        if ($classification === null) {
            return;
        }

        $supplier->loadMissing('company');
        $supplierClassification = $supplier->company?->company_classification;

        $matches = $supplierClassification instanceof CompanyClassification
            ? $supplierClassification === $classification
            : (string) $supplierClassification === $classification->value;

        if (! $matches) {
            throw ValidationException::withMessages([
                'company_classification' => 'The selected supplier does not match the chosen classification.',
            ]);
        }
    }

    protected function resolveResellerCompany(User $reseller): Company
    {
        $company = $reseller->company;

        if (! $company || ! $company->isResellerCompany()) {
            throw ValidationException::withMessages([
                'reseller' => 'The selected user is not a reseller company owner.',
            ]);
        }

        return $company;
    }

    /**
     * @return list<int>
     */
    protected function resellerAllowedMarketIds(User $reseller): array
    {
        $company = $reseller->company;

        if (! $company) {
            return [];
        }

        return $company->allowedMarkets()->pluck('markets.id')->map(fn ($id) => (int) $id)->all();
    }
}
