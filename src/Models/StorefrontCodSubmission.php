<?php

namespace Feeder\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StorefrontCodSubmission extends Model
{
    public const STATUS_PROCESSING = 'PROCESSING';

    public const STATUS_COMPLETED = 'COMPLETED';

    public const STATUS_FAILED = 'FAILED';

    protected $table = 'storefront_cod_submissions';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(StorefrontProductLink::class, 'storefront_product_link_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED && $this->order_id !== null;
    }

    public function isProcessing(): bool
    {
        return $this->status === self::STATUS_PROCESSING;
    }

    protected function casts(): array
    {
        return [
            'processing_started_at' => 'datetime',
        ];
    }
}
