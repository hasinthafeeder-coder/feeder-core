<?php

namespace Feeder\Core\Models;

use Feeder\Core\Services\UuidService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ReorderDeskAccount extends Model
{
    protected $table = 'reorder_desk_accounts';

    protected $fillable = [
        'uuid',
        'user_id',
        'parent_supplier_user_id',
        'company_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (ReorderDeskAccount $account): void {
            if (empty($account->uuid)) {
                $account->uuid = UuidService::generate();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parentSupplier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'parent_supplier_user_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(
            Product::class,
            'product_reorder_desk_account',
            'reorder_desk_account_id',
            'product_id'
        )->withTimestamps();
    }
}
