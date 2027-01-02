<?php

namespace Feeder\Core\Models;

use Feeder\Core\Services\UuidService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResellerCompanyRank extends Model
{
    public $incrementing = true;

    protected $keyType = 'int';

    protected $fillable = [
        'uuid',
        'reseller_company_id',
        'current_rank_code',
        'current_rank_activated_at',
        'pending_rank_code',
        'pending_qualified_at',
        'pending_activation_on',
        'last_evaluated_at',
    ];

    protected function casts(): array
    {
        return [
            'current_rank_activated_at' => 'datetime',
            'pending_qualified_at' => 'datetime',
            'pending_activation_on' => 'date',
            'last_evaluated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $rank): void {
            if (empty($rank->uuid)) {
                $rank->uuid = UuidService::generate();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function resellerCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'reseller_company_id');
    }
}
