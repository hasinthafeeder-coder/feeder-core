<?php

namespace Feeder\Core\Models;

use Feeder\Core\Enums\IntegrationClientStatus;
use Feeder\Core\Enums\IntegrationProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IntegrationClient extends Model
{
    protected $table = 'integration_clients';

    protected $guarded = [];

    protected $hidden = [
        'secret_hash',
        'secret_hash_previous',
    ];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function grants(): HasMany
    {
        return $this->hasMany(IntegrationGrant::class, 'integration_client_id');
    }

    public function nonces(): HasMany
    {
        return $this->hasMany(IntegrationRequestNonce::class, 'integration_client_id');
    }

    public function isActive(): bool
    {
        $status = $this->status instanceof IntegrationClientStatus
            ? $this->status
            : IntegrationClientStatus::tryFrom((string) $this->status);

        return $status === IntegrationClientStatus::ACTIVE;
    }

    protected function casts(): array
    {
        return [
            'provider' => IntegrationProvider::class,
            'status' => IntegrationClientStatus::class,
            'allowed_ips' => 'array',
            'previous_secret_expires_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }
}
