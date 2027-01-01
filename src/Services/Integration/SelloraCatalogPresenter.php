<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\ProductStatus;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Services\StockService;
use Feeder\Core\Support\ResellerProductPricing;

/**
 * Whitelists customer-facing catalog fields for the Integration API.
 *
 * Never emits cost, company_commission, profit, supplier economics, or pending_changes.
 * Stock, reseller price, image URLs, and deletion markers are added only when the
 * grant includes stock:read, so existing Sellora clients keep the previous payload.
 */
class SelloraCatalogPresenter
{
    public function __construct(
        private readonly StockService $stockService,
        private readonly IntegrationCatalogPriceResolver $priceResolver,
    ) {}

    /**
     * @param  array{expose_bizbot_fields?: bool, reseller_id?: int|null}  $options
     * @return array<string, mixed>
     */
    public function present(Product $product, array $options = []): array
    {
        $exposeBizbotFields = (bool) ($options['expose_bizbot_fields'] ?? false);
        $resellerId = isset($options['reseller_id']) ? (int) $options['reseller_id'] : null;

        $status = $product->status instanceof ProductStatus
            ? $product->status->value
            : (string) $product->status;

        $priceLocked = (bool) $product->price_locked;

        $payload = [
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
                ->map(function ($image) use ($exposeBizbotFields) {
                    $row = [
                        'file_uuid' => $image->file_uuid,
                        'is_primary' => (bool) $image->is_primary,
                        'sort_order' => (int) $image->sort_order,
                    ];

                    if ($exposeBizbotFields && is_string($image->file_uuid) && $image->file_uuid !== '') {
                        $row['url'] = '/api/integration/v1/files/'.$image->file_uuid;
                    }

                    return $row;
                })
                ->filter(static fn (array $image) => is_string($image['file_uuid']) && $image['file_uuid'] !== '')
                ->values()
                ->all(),
            'variants' => $product->variants
                ->map(fn (ProductVariant $variant) => $this->presentVariant(
                    $product,
                    $variant,
                    $priceLocked,
                    $exposeBizbotFields,
                    $resellerId,
                ))
                ->values()
                ->all(),
            'updated_at' => optional($product->updated_at)?->toIso8601String(),
            'published_at' => optional($product->published_at)?->toIso8601String(),
        ];

        if ($exposeBizbotFields) {
            $payload['supplier_uuid'] = $product->supplier?->company?->uuid ?? $product->supplier?->uuid;
            $payload['deleted'] = false;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentVariant(
        Product $product,
        ProductVariant $variant,
        bool $priceLocked,
        bool $exposeBizbotFields,
        ?int $resellerId,
    ): array {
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

        if ($exposeBizbotFields && $resellerId !== null) {
            $resolved = $this->priceResolver->resolve($product, $variant, $resellerId);
            $payload['reseller_selling_price'] = $resolved['price'];
            $payload['customer_unit_price'] = $resolved['price'];
            $payload['available_qty'] = $this->stockService->availableQuantityForVariant((int) $variant->id);
            $payload['updated_at'] = optional($variant->updated_at)?->toIso8601String();
            $payload['_price_source'] = $resolved['source'];
        }

        return $payload;
    }
}
