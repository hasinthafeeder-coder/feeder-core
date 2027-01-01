<?php

namespace Feeder\Core\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Authorization\Traits\HasPermissions;

class User extends Authenticatable
{
    use SoftDeletes;
    use HasPermissions;

    protected $guarded = [];

    protected $table = 'users';

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function directPermissions(): BelongsToMany
    {
        return $this->belongsToMany(
            Permission::class,
            'user_permissions'
        )->withPivot('allowed')->withTimestamps();
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    public function referralCode(): HasOne
    {
        return $this->hasOne(ReferralCode::class, 'user_id');
    }

    public function parentReseller(): HasOne
    {
        return $this->hasOne(ReferralRelationship::class, 'child_user_id');
    }

    public function childResellers(): HasMany
    {
        return $this->hasMany(ReferralRelationship::class, 'parent_user_id');
    }

    public function supplierCourierAccounts(): HasMany
    {
        return $this->hasMany(SupplierCourierAccount::class, 'supplier_id');
    }

    public function courierAssignment(): HasOne
    {
        return $this->hasOne(CourierUserAssignment::class, 'user_id');
    }

    public function isCourierUser(): bool
    {
        $this->loadMissing('role');

        return $this->role !== null
            && ! $this->role->trashed()
            && $this->role->slug === 'courier';
    }

    public function assignedCourierServiceId(): ?int
    {
        $this->loadMissing('courierAssignment');

        return $this->courierAssignment?->courier_service_id !== null
            ? (int) $this->courierAssignment->courier_service_id
            : null;
    }

    public function isMasterReseller(): bool
    {
        return (bool) $this->is_master_reseller;
    }

    public function isReseller(): bool
    {
        return $this->company?->isResellerCompany() ?? false;
    }

    public function isSupplier(): bool
    {
        return $this->company?->isSupplierCompany() ?? false;
    }

    public function isProSupplier(): bool
    {
        if (! $this->isSupplier()) {
            return false;
        }

        return $this->company?->isProSupplier() ?? false;
    }

    public function getIsProAttribute(): bool
    {
        return $this->isProSupplier();
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * Products supplied by this user.
     */
    public function suppliedProducts(): HasMany
    {
        return $this->hasMany(
            Product::class,
            'supplier_id'
        );
    }

    public function supplierAssignments(): HasMany
    {
        return $this->hasMany(ResellerSupplierAssignment::class, 'reseller_id');
    }

    public function resellerAssignments(): HasMany
    {
        return $this->hasMany(ResellerSupplierAssignment::class, 'supplier_id');
    }

    /**
     * Suppliers assigned to this reseller for product availability.
     */
    public function assignedSuppliers(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'reseller_supplier_assignments',
            'reseller_id',
            'supplier_id'
        )->withPivot(['id', 'uuid', 'assigned_by'])
            ->withTimestamps();
    }

    /**
     * Resellers this supplier is assigned to.
     */
    public function assignedResellers(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'reseller_supplier_assignments',
            'supplier_id',
            'reseller_id'
        )->withPivot(['id', 'uuid', 'assigned_by'])
            ->withTimestamps();
    }

    public function marketServiceChargeOverrides(): HasMany
    {
        return $this->hasMany(ResellerMarketServiceChargeOverride::class);
    }

    public function introducerBonusTargetExceptionUpdatedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'introducer_bonus_target_exception_updated_by');
    }

    public function reorderDeskAccount(): HasOne
    {
        return $this->hasOne(ReorderDeskAccount::class, 'user_id');
    }

    public function managedReorderDeskAccounts(): HasMany
    {
        return $this->hasMany(ReorderDeskAccount::class, 'parent_supplier_user_id');
    }

    protected function casts(): array
    {
        return [
            'status' => UserStatus::class,
            'is_master_reseller' => 'boolean',
            'introducer_bonus_target_exception' => 'boolean',
            'introducer_bonus_target_exception_updated_at' => 'datetime',
            'last_login_at' => 'datetime',
            'reseller_service_charge_override' => 'decimal:2',
        ];
    }
}
