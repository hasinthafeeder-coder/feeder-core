<?php

namespace Feeder\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegrationCatalogSyncItem extends Model
{
    protected $table = 'integration_catalog_sync_items';

    protected $guarded = [];

    public function grant(): BelongsTo
    {
        return $this->belongsTo(IntegrationGrant::class, 'integration_grant_id');
    }

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }
}
