<?php

namespace Feeder\Core\Models;

use Feeder\Core\Enums\ResellerMonthlyOrderTargetReceiptStatus;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResellerMonthlyOrderTargetReceipt extends Model
{
    protected $table = 'reseller_monthly_order_target_receipts';

    protected $fillable = [
        'uuid',
        'obligation_id',
        'file_uuid',
        'original_name',
        'review_status',
        'submitted_by',
        'submitted_at',
        'reviewed_by',
        'reviewed_at',
        'rejection_remark',
        'replaces_receipt_id',
    ];

    protected function casts(): array
    {
        return [
            'review_status' => ResellerMonthlyOrderTargetReceiptStatus::class,
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $receipt): void {
            if (empty($receipt->uuid)) {
                $receipt->uuid = UuidService::generate();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function obligation(): BelongsTo
    {
        return $this->belongsTo(ResellerMonthlyOrderTargetObligation::class, 'obligation_id');
    }

    public function submittedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function replacesReceipt(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_receipt_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class, 'file_uuid', 'uuid');
    }
}
