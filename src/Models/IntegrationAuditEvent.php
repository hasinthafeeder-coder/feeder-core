<?php

namespace Feeder\Core\Models;

use Feeder\Core\Enums\IntegrationAuditEventType;
use Feeder\Core\Enums\IntegrationProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegrationAuditEvent extends Model
{
    public $timestamps = false;

    protected $table = 'integration_audit_events';

    protected $guarded = [];

    public function client(): BelongsTo
    {
        return $this->belongsTo(IntegrationClient::class, 'integration_client_id');
    }

    public function grant(): BelongsTo
    {
        return $this->belongsTo(IntegrationGrant::class, 'integration_grant_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    protected function casts(): array
    {
        return [
            'provider' => IntegrationProvider::class,
            'event_type' => IntegrationAuditEventType::class,
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
