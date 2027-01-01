<?php

namespace Feeder\Core\Models;

use Feeder\Core\Enums\IntegrationGrantStatus;
use Feeder\Core\Enums\IntegrationProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IntegrationGrant extends Model
{
    protected $table = 'integration_grants';

    protected $guarded = [];

    protected $hidden = [
        'grant_token_hash',
        'grant_token_hash_previous',
    ];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(IntegrationClient::class, 'integration_client_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by_user_id');
    }

    public function catalogPrincipal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'catalog_principal_user_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    public function auditEvents(): HasMany
    {
        return $this->hasMany(IntegrationAuditEvent::class, 'integration_grant_id');
    }

    public function hasScope(string $scope): bool
    {
        $scopes = $this->scopes ?? [];

        return is_array($scopes) && in_array($scope, $scopes, true);
    }

    public function providerValue(): string
    {
        return $this->provider instanceof IntegrationProvider
            ? $this->provider->value
            : (string) $this->provider;
    }

    public function isActive(): bool
    {
        $status = $this->status instanceof IntegrationGrantStatus
            ? $this->status
            : IntegrationGrantStatus::tryFrom((string) $this->status);

        if ($status !== IntegrationGrantStatus::ACTIVE) {
            return false;
        }

        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return false;
        }

        return true;
    }

    protected function casts(): array
    {
        return [
            'provider' => IntegrationProvider::class,
            'status' => IntegrationGrantStatus::class,
            'scopes' => 'array',
            'authorized_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'previous_token_expires_at' => 'datetime',
        ];
    }
}
