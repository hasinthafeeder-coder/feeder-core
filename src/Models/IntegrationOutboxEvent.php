<?php

namespace Feeder\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegrationOutboxEvent extends Model
{
    protected $table = 'integration_outbox_events';

    protected $guarded = [];

    public function grant(): BelongsTo
    {
        return $this->belongsTo(IntegrationGrant::class, 'integration_grant_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }
}
