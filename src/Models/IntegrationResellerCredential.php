<?php

namespace Feeder\Core\Models;

use Feeder\Core\Enums\IntegrationProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegrationResellerCredential extends Model
{
    protected $table = 'integration_reseller_credentials';

    protected $guarded = [];

    protected $hidden = [
        'secret_hash',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function isActive(): bool
    {
        return (string) $this->status === 'active' && $this->revoked_at === null;
    }

    protected function casts(): array
    {
        return [
            'provider' => IntegrationProvider::class,
            'issued_at' => 'datetime',
            'rotated_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
