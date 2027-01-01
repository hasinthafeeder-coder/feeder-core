<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\StorefrontProductLink;
use Feeder\Core\Support\ResellerProductPricing;
use InvalidArgumentException;

/**
 * Resolves the reseller-facing catalog/order price for BizBot grants.
 *
 * Order of preference (FEEDER_INTEGRATION.md §6.2):
 * 1. storefront_product_links.selected_selling_price for this reseller + product
 * 2. locked/variant selling price via ResellerProductPricing::customerUnitPrice
 * 3. suggested_price_min as last resort
 */
class IntegrationCatalogPriceResolver
{
    /**
     * @return array{price: string, source: string, numeric: float}
     */
    public function resolve(Product $product, ProductVariant $variant, int $resellerId): array
    {
        $priceLocked = (bool) $product->price_locked;
        $linkPrice = $this->storefrontLinkPrice($resellerId, (int) $product->id);

        if ($linkPrice !== null && ! $priceLocked) {
            try {
                $numeric = ResellerProductPricing::customerUnitPrice($variant, false, $linkPrice);

                return $this->result($numeric, 'storefront_link');
            } catch (InvalidArgumentException) {
                // Fall through to locked/suggested rules when the saved link price is no longer valid.
            }
        }

        if ($priceLocked) {
            $numeric = ResellerProductPricing::customerUnitPrice($variant, true);

            return $this->result($numeric, 'locked');
        }

        $fallback = ResellerProductPricing::defaultCustomerUnitPrice($variant, false);
        if ($fallback === null) {
            throw new InvalidArgumentException(ResellerProductPricing::ERROR_SUGGESTED_RANGE_UNAVAILABLE);
        }

        return $this->result($fallback, 'suggested_min');
    }

    public function assertMatches(
        Product $product,
        ProductVariant $variant,
        int $resellerId,
        float $submittedPrice,
    ): float {
        $resolved = $this->resolve($product, $variant, $resellerId);
        $submitted = round($submittedPrice, 2);

        if (abs($resolved['numeric'] - $submitted) > 0.001) {
            throw new InvalidArgumentException('unit_selling_price_mismatch');
        }

        return $resolved['numeric'];
    }

    private function storefrontLinkPrice(int $resellerId, int $productId): ?float
    {
        $price = StorefrontProductLink::query()
            ->where('reseller_id', $resellerId)
            ->where('product_id', $productId)
            ->value('selected_selling_price');

        if ($price === null || $price === '') {
            return null;
        }

        return round((float) $price, 2);
    }

    /**
     * @return array{price: string, source: string, numeric: float}
     */
    private function result(float $numeric, string $source): array
    {
        $rounded = round($numeric, 2);

        return [
            'price' => number_format($rounded, 2, '.', ''),
            'source' => $source,
            'numeric' => $rounded,
        ];
    }
}
