<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Models\IntegrationCatalogSyncItem;
use Feeder\Core\Models\IntegrationGrant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class IntegrationCatalogSyncService
{
    /**
     * Compare the grant's full current catalog against previously seen products.
     *
     * Must receive the complete visible UUID set, never a single page.
     *
     * @param  list<string>  $visibleProductUuids
     * @return list<array<string, mixed>>
     */
    public function syncAndCollectDeletions(
        IntegrationGrant $grant,
        array $visibleProductUuids,
        ?Carbon $updatedSince,
    ): array {
        if (! Schema::hasTable('integration_catalog_sync_items')) {
            return [];
        }

        $now = now();
        $visible = array_values(array_unique(array_filter($visibleProductUuids)));
        $visibleLookup = array_fill_keys($visible, true);

        foreach ($visible as $productUuid) {
            IntegrationCatalogSyncItem::query()->updateOrCreate(
                [
                    'integration_grant_id' => $grant->id,
                    'product_uuid' => $productUuid,
                ],
                [
                    'last_seen_at' => $now,
                    'deleted_at' => null,
                ],
            );
        }

        $existing = IntegrationCatalogSyncItem::query()
            ->where('integration_grant_id', $grant->id)
            ->get();

        $deletions = [];

        foreach ($existing as $item) {
            if (isset($visibleLookup[$item->product_uuid])) {
                continue;
            }

            if ($item->deleted_at === null) {
                $item->forceFill(['deleted_at' => $now])->save();
            }

            if ($updatedSince === null) {
                continue;
            }

            if ($item->deleted_at !== null && $item->deleted_at->lt($updatedSince)) {
                continue;
            }

            $deletions[$item->product_uuid] = [
                'product_uuid' => $item->product_uuid,
                'deleted' => true,
                'updated_at' => optional($item->fresh()->deleted_at)?->toIso8601String() ?? $now->toIso8601String(),
            ];
        }

        return array_values($deletions);
    }
}
