<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\ProductStatus;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Support\ResellerProductPricing;

/**
 * Whitelists customer-facing catalog fields for the Sellora Integration API.
 *
 * Never emits cost, company_commission, profit, supplier economics, pending_changes,
 * or stock/availability (Phase 2C: stock not authorized for exposure).
 */
class SelloraCatalogPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function present(Product $product): array
    {
        $status = $product->status instanceof ProductStatus
            ? $product->status->value
            : (string) $product->status;

        $priceLocked = (bool) $product->price_locked;

        return [
            'product_uuid' => $product->uuid,
            'name' => $product->name,
            'slug' => $product->slug,
            'status' => $status,
            'sellable' => true,
            'price_locked' => $priceLocked,
            'market_uuid' => $product->market?->uuid,
            'currency_code' => $product->market?->currency?->iso_code,
            'category' => $product->category === null ? null : [
                'id' => (string) $product->category->id,
                'name' => $product->category->name,
                'slug' => $product->category->slug,
            ],
            'descriptions' => $product->descriptions
                ->map(static fn ($description) => [
                    'language_code' => (string) $description->language_code,
                    'description' => (string) $description->description,
                ])
                ->values()
                ->all(),
            'images' => $product->images
                ->map(static fn ($image) => [
                    'file_uuid' => $image->file_uuid,
                    'is_primary' => (bool) $image->is_primary,
                    'sort_order' => (int) $image->sort_order,
                ])
                ->filter(static fn (array $image) => is_string($image['file_uuid']) && $image['file_uuid'] !== '')
                ->values()
                ->all(),
            'variants' => $product->variants
                ->map(fn (ProductVariant $variant) => $this->presentVariant($variant, $priceLocked))
                ->values()
                ->all(),
            'updated_at' => optional($product->updated_at)?->toIso8601String(),
            'published_at' => optional($product->published_at)?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentVariant(ProductVariant $variant, bool $priceLocked): array
    {
        $customerUnitPrice = ResellerProductPricing::defaultCustomerUnitPrice($variant, $priceLocked);

        $payload = [
            'variant_uuid' => $variant->uuid,
            'name' => $variant->name,
            'barcode' => $variant->barcode,
            'is_active' => (bool) $variant->is_active,
            'weight' => $variant->weight !== null ? round((float) $variant->weight, 3) : null,
            'sort_order' => (int) $variant->sort_order,
            'customer_unit_price' => $customerUnitPrice,
        ];

        if (! $priceLocked) {
            $payload['suggested_price_min'] = $variant->suggested_price_min !== null
                ? round((float) $variant->suggested_price_min, 2)
                : null;
            $payload['suggested_price_max'] = $variant->suggested_price_max !== null
                ? round((float) $variant->suggested_price_max, 2)
                : null;
        }

        return $payload;
    }
}
