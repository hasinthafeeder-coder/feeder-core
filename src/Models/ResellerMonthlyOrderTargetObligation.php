<?php

namespace Feeder\Core\Models;

use Feeder\Core\Enums\ResellerMonthlyOrderTargetObligationStatus;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ResellerMonthlyOrderTargetObligation extends Model
{
    protected $table = 'reseller_monthly_order_target_obligations';

    protected $fillable = [
        'uuid',
        'reseller_company_id',
        'reseller_owner_user_id',
        'market_id',
        'market_code_snapshot',
        'timezone_snapshot',
        'period_year',
        'period_month',
        'target_count_snapshot',
        'eligible_order_count',
        'fine_amount_snapshot',
        'currency_id',
        'currency_code_snapshot',
        'enforcement_enabled_snapshot',
        'status',
        'target_met',
        'suspension_applied',
        'suspension_applied_at',
        'auto_suspend_suppressed_at',
        'auto_suspend_suppressed_by',
        'auto_suspend_suppressed_reason',
        'evaluated_at',
        'notification_sent_at',
        'paid_at',
        'paid_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => ResellerMonthlyOrderTargetObligationStatus::class,
            'target_count_snapshot' => 'integer',
            'eligible_order_count' => 'integer',
            'fine_amount_snapshot' => 'decimal:2',
            'enforcement_enabled_snapshot' => 'boolean',
            'target_met' => 'boolean',
            'suspension_applied' => 'boolean',
            'suspension_applied_at' => 'datetime',
            'auto_suspend_suppressed_at' => 'datetime',
            'evaluated_at' => 'datetime',
            'notification_sent_at' => 'datetime',
            'paid_at' => 'datetime',
            'period_year' => 'integer',
            'period_month' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $obligation): void {
            if (empty($obligation->uuid)) {
                $obligation->uuid = UuidService::generate();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function periodLabel(): string
    {
        return sprintf('%04d-%02d', $this->period_year, $this->period_month);
    }

    public function hasOpenFine(): bool
    {
        $status = $this->status instanceof ResellerMonthlyOrderTargetObligationStatus
            ? $this->status
            : ResellerMonthlyOrderTargetObligationStatus::tryFrom((string) $this->status);

        return $status?->isOpenFine() === true;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'reseller_company_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reseller_owner_user_id');
    }

    public function market(): BelongsTo
    {
        return $this->belongsTo(Market::class, 'market_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(ResellerMonthlyOrderTargetReceipt::class, 'obligation_id');
    }

    public function latestReceipt(): HasOne
    {
        return $this->hasOne(ResellerMonthlyOrderTargetReceipt::class, 'obligation_id')->latestOfMany('id');
    }

    public function paidByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function autoSuspendSuppressedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auto_suspend_suppressed_by');
    }
}
