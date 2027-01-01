<?php

namespace Feeder\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegrationOrderSubmission extends Model
{
    protected $table = 'integration_order_submissions';

    protected $guarded = [];

    public function grant(): BelongsTo
    {
        return $this->belongsTo(IntegrationGrant::class, 'integration_grant_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
