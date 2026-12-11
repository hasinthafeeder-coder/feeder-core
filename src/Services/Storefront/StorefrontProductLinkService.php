<?php

namespace Feeder\Core\Services\Storefront;

use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\StorefrontProductLink;
use Feeder\Core\Models\User;
use Feeder\Core\Services\ProductEligibilityService;
use Feeder\Core\Services\UuidService;
use Feeder\Core\Support\ResellerProductPricing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Issues and resolves one-time reseller/product storefront referral links.
 *
 * Public URLs expose only the short token — never reseller or product IDs.
 * Generation is idempotent per reseller/product pair. Resolve always
 * revalidates sellability, web_visible, assignment, and market access.
 */
class StorefrontProductLinkService
{
    public const TOKEN_LENGTH = 8;

    private const TOKEN_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public function __construct(
        private readonly ProductEligibilityService $productEligibilityService,
    ) {}

    public function ensureLink(
        User $reseller,
        Product $product,
        ?float $selectedSellingPrice = null,
    ): StorefrontProductLink {
        if (! $this->isResellerEligibleForStorefrontProduct($reseller, $product)) {
            throw ValidationException::withMessages([
                'product' => ['This product is not available for storefront link generation.'],
            ]);
        }

        $resolvedPrice = $this->resolvePriceForNewLink($product, $selectedSellingPrice);

        return DB::transaction(function () use ($reseller, $product, $resolvedPrice): StorefrontProductLink {
            $existing = StorefrontProductLink::query()
                ->where('reseller_id', $reseller->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            try {
                return StorefrontProductLink::query()->create([
                    'uuid' => UuidService::generate(),
                    'reseller_id' => $reseller->id,
                    'product_id' => $product->id,
                    'token' => $this->generateUniqueToken(),
                    'selected_selling_price' => $resolvedPrice,
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                return $this->recoverExistingLink($reseller, $product, $exception);
            } catch (QueryException $exception) {
                if (! $this->isUniqueConstraintViolation($exception)) {
                    throw $exception;
                }

                return $this->recoverExistingLink($reseller, $product, $exception);
            }
        });
    }

    public function updateSelectedSellingPrice(
        User $reseller,
        Product $product,
        float $selectedSellingPrice,
    ): StorefrontProductLink {
        if (! $this->isResellerEligibleForStorefrontProduct($reseller, $product)) {
            throw ValidationException::withMessages([
                'product' => ['This product is not available for storefront link updates.'],
            ]);
        }

        if ((bool) $product->price_locked) {
            throw ValidationException::withMessages([
                'selected_selling_price' => ['Locked-price products use each variant selling price and cannot store a custom link price.'],
            ]);
        }

        $resolvedPrice = $this->assertUnlockedPriceInSuggestedRange($product, $selectedSellingPrice);

        return DB::transaction(function () use ($reseller, $product, $resolvedPrice): StorefrontProductLink {
            $link = StorefrontProductLink::query()
                ->where('reseller_id', $reseller->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if ($link === null) {
                throw ValidationException::withMessages([
                    'storefront' => ['Generate a storefront link before updating its selling price.'],
                ]);
            }

            $link->forceFill([
                'selected_selling_price' => $resolvedPrice,
            ])->save();

            return $link->fresh() ?? $link;
        });
    }

    public function findExistingLink(User $reseller, Product $product): ?StorefrontProductLink
    {
        return StorefrontProductLink::query()
            ->where('reseller_id', $reseller->id)
            ->where('product_id', $product->id)
            ->first();
    }

    /**
     * Resolve a public token to an eligible link, or null when missing/ineligible.
     */
    public function resolveEligibleByToken(string $token): ?StorefrontProductLink
    {
        $normalized = trim($token);

        if (! $this->isValidTokenFormat($normalized)) {
            return null;
        }

        $link = StorefrontProductLink::query()
            ->where('token', $normalized)
            ->with([
                'reseller.company',
                'product.category',
                'product.descriptions',
                'product.variants',
                'product.images.file',
                'product.supplier.company',
                'product.market.country',
                'product.market.currency',
            ])
            ->first();

        if ($link === null || $link->reseller === null || $link->product === null) {
            return null;
        }

        if (! $this->isResellerEligibleForStorefrontProduct($link->reseller, $link->product)) {
            return null;
        }

        return $link;
    }

    public function isResellerEligibleForStorefrontProduct(User $reseller, Product $product): bool
    {
        return $this->accessibleStorefrontQuery($reseller)
            ->whereKey($product->getKey())
            ->exists();
    }

    public function accessibleStorefrontQuery(User $reseller): Builder
    {
        $allowedMarketIds = $this->allowedMarketIds($reseller);

        return $this->productEligibilityService
            ->scopeSellable(Product::query()->forReseller((int) $reseller->id))
            ->where('web_visible', true)
            ->when(
                $allowedMarketIds !== [],
                fn (Builder $query) => $query->whereIn('market_id', $allowedMarketIds),
                fn (Builder $query) => $query->whereRaw('1 = 0')
            );
    }

    public function pricingReferenceVariant(Product $product): ProductVariant
    {
        $product->loadMissing('variants');

        foreach ($this->sortedVariants($product) as $variant) {
            if ($this->productEligibilityService->isVariantSellable($variant)) {
                return $variant;
            }
        }

        throw ValidationException::withMessages([
            'product' => ['This product has no eligible variant available for storefront pricing.'],
        ]);
    }

    /**
     * @return array{min: float, max: float}|null
     */
    public function suggestedPriceRange(Product $product): ?array
    {
        if ((bool) $product->price_locked) {
            return null;
        }

        $variant = $this->pricingReferenceVariant($product);
        $min = $variant->suggested_price_min !== null ? round((float) $variant->suggested_price_min, 2) : null;
        $max = $variant->suggested_price_max !== null ? round((float) $variant->suggested_price_max, 2) : null;

        if ($min === null || $max === null) {
            return null;
        }

        return ['min' => $min, 'max' => $max];
    }

    public function resolveUnitSellingPriceForOrder(
        StorefrontProductLink $link,
        Product $product,
        ProductVariant $variant,
    ): float {
        if ((bool) $product->price_locked) {
            try {
                return ResellerProductPricing::customerUnitPrice($variant, true, null);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([
                    'product' => ['This product does not have a valid locked selling price.'],
                ]);
            }
        }

        if ($link->selected_selling_price === null) {
            throw ValidationException::withMessages([
                'product' => ['This product link has no saved selling price.'],
            ]);
        }

        try {
            return ResellerProductPricing::customerUnitPrice(
                $variant,
                false,
                (float) $link->selected_selling_price,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'product' => [$this->selectedPriceErrorMessage($exception->getMessage())],
            ]);
        }
    }

    public function publicUrl(StorefrontProductLink $link): string
    {
        $base = $this->normalizedPublicBaseUrl();

        if ($base === '') {
            throw ValidationException::withMessages([
                'storefront' => ['STOREFRONT_PUBLIC_URL is not configured.'],
            ]);
        }

        return $base.'/'.$link->token;
    }

    public function normalizedPublicBaseUrl(): string
    {
        $configured = (string) config('feeder.storefront.public_url', '');

        return $this->normalizePublicBaseUrl($configured);
    }

    public function normalizePublicBaseUrl(string $url): string
    {
        $trimmed = trim($url);

        if ($trimmed === '') {
            return '';
        }

        return rtrim($trimmed, '/');
    }

    public function isValidTokenFormat(string $token): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9]{'.self::TOKEN_LENGTH.'}$/', $token);
    }

    public function generateUniqueToken(): string
    {
        $attempts = 0;

        do {
            $token = $this->generateToken();
            $attempts++;

            if ($attempts > 32) {
                throw new \RuntimeException('Unable to allocate a unique storefront product link token.');
            }
        } while (
            StorefrontProductLink::query()->where('token', $token)->exists()
        );

        return $token;
    }

    public function generateToken(): string
    {
        $alphabet = self::TOKEN_ALPHABET;
        $max = strlen($alphabet) - 1;
        $token = '';

        for ($i = 0; $i < self::TOKEN_LENGTH; $i++) {
            $token .= $alphabet[random_int(0, $max)];
        }

        return $token;
    }

    private function resolvePriceForNewLink(Product $product, ?float $selectedSellingPrice): ?float
    {
        if ((bool) $product->price_locked) {
            $variant = $this->pricingReferenceVariant($product);

            try {
                ResellerProductPricing::customerUnitPrice($variant, true, null);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([
                    'product' => ['This product does not have a valid locked selling price.'],
                ]);
            }

            return null;
        }

        if ($selectedSellingPrice === null) {
            throw ValidationException::withMessages([
                'selected_selling_price' => ['A selling price within the suggested range is required for unlocked products.'],
            ]);
        }

        return $this->assertUnlockedPriceInSuggestedRange($product, $selectedSellingPrice);
    }

    private function assertUnlockedPriceInSuggestedRange(Product $product, float $selectedSellingPrice): float
    {
        $variant = $this->pricingReferenceVariant($product);

        try {
            return ResellerProductPricing::customerUnitPrice($variant, false, $selectedSellingPrice);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'selected_selling_price' => [$this->selectedPriceErrorMessage($exception->getMessage())],
            ]);
        }
    }

    private function selectedPriceErrorMessage(string $code): string
    {
        return match ($code) {
            ResellerProductPricing::ERROR_SELECTED_PRICE_REQUIRED =>
                'A selling price within the suggested range is required.',
            ResellerProductPricing::ERROR_SUGGESTED_RANGE_UNAVAILABLE =>
                'This product has no valid suggested selling-price range.',
            ResellerProductPricing::ERROR_SELECTED_PRICE_OUT_OF_RANGE =>
                'The selling price must be between the suggested minimum and maximum.',
            default => 'The selected selling price is invalid.',
        };
    }

    /**
     * @return \Illuminate\Support\Collection<int, ProductVariant>
     */
    private function sortedVariants(Product $product)
    {
        return $product->variants
            ->sortBy(fn (ProductVariant $variant) => [(int) $variant->sort_order, (int) $variant->id])
            ->values();
    }

    private function recoverExistingLink(User $reseller, Product $product, \Throwable $exception): StorefrontProductLink
    {
        $recovered = StorefrontProductLink::query()
            ->where('reseller_id', $reseller->id)
            ->where('product_id', $product->id)
            ->first();

        if ($recovered !== null) {
            return $recovered;
        }

        throw $exception;
    }

    /**
     * @return list<int>
     */
    private function allowedMarketIds(User $reseller): array
    {
        $company = $reseller->company;

        if ($company === null) {
            $reseller->loadMissing('company');
            $company = $reseller->company;
        }

        if ($company === null) {
            return [];
        }

        return $company->allowedMarkets()
            ->pluck('markets.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $sqlState === '23000' || $driverCode === 1062;
    }
}
