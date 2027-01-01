<?php

namespace Feeder\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegrationWebhookEndpoint extends Model
{
    protected $table = 'integration_webhook_endpoints';

    protected $guarded = [];

    protected $hidden = [
        'signing_secret_encrypted',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(IntegrationClient::class, 'integration_client_id');
    }

    public function grant(): BelongsTo
    {
        return $this->belongsTo(IntegrationGrant::class, 'integration_grant_id');
    }

    public function isActive(): bool
    {
        return (string) $this->status === 'active';
    }
}
