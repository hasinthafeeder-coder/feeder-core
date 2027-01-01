<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\IntegrationErrorCode;
use Feeder\Core\Exceptions\Integration\IntegrationAuthException;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\File;
use Feeder\Core\Models\IntegrationGrant;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductImage;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\User;
use Feeder\Core\Services\ProductEligibilityService;
use Feeder\Core\Services\StockService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Read-only sellable catalog for Integration API grants, scoped by catalog principal.
 *
 * Mirrors reseller portal sellable set: ProductEligibilityService + supplier
 * assignment (forReseller) + company allowed markets. Does not require web_visible.
 */
class SelloraCatalogService
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 50;

    public const MAX_STOCK_VARIANTS = 50;

    public function __construct(
        private readonly ProductEligibilityService $productEligibilityService,
        private readonly SelloraCatalogPresenter $presenter,
        private readonly IntegrationCatalogSyncService $catalogSyncService,
        private readonly StockService $stockService,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array<string, int>, price_source: string, deletions: list<array<string, mixed>>}
     */
    public function listProducts(IntegrationGrant $grant, array $filters): array
    {
        [$company, $principal] = $this->resolveCatalogContext($grant);
        $exposeBizbotFields = $grant->hasScope('stock:read');

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE);
        if ($perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw ValidationException::withMessages([
                'per_page' => ['per_page must be between 1 and '.self::MAX_PER_PAGE.'.'],
            ]);
        }

        $query = $this->sellableCatalogQuery($company, $principal);

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            if (mb_strlen($search) > 100) {
                throw ValidationException::withMessages([
                    'search' => ['search must be at most 100 characters.'],
                ]);
            }

            $query->where(function (Builder $inner) use ($search): void {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        $updatedSince = null;
        $updatedSinceRaw = $filters['updated_since'] ?? null;
        if (is_string($updatedSinceRaw) && trim($updatedSinceRaw) !== '') {
            try {
                $updatedSince = Carbon::parse($updatedSinceRaw);
            } catch (\Throwable) {
                throw ValidationException::withMessages([
                    'updated_since' => ['updated_since must be a valid ISO-8601 datetime.'],
                ]);
            }

            $query->where('updated_at', '>=', $updatedSince);
        }

        $eager = [
            'category',
            'variants',
            'images.file',
            'descriptions',
            'market.currency',
        ];
        if ($exposeBizbotFields) {
            $eager[] = 'supplier.company';
        }

        /** @var LengthAwarePaginator $paginator */
        $paginator = $query
            ->with($eager)
            ->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $presentOptions = [
            'expose_bizbot_fields' => $exposeBizbotFields,
            'reseller_id' => (int) $principal->id,
        ];

        $items = collect($paginator->items())
            ->map(fn (Product $product) => $this->presenter->present($product, $presentOptions))
            ->values()
            ->all();

        $deletions = [];
        $priceSource = 'ResellerProductPricing::defaultCustomerUnitPrice';

        if ($exposeBizbotFields) {
            $visibleUuids = $this->sellableCatalogQuery($company, $principal)
                ->pluck('uuid')
                ->map(fn ($uuid) => (string) $uuid)
                ->all();
            $deletions = $this->catalogSyncService->syncAndCollectDeletions($grant, $visibleUuids, $updatedSince);
            $priceSource = $this->resolveListPriceSource($items);
            $items = $this->stripInternalVariantFields($items);
            if ($updatedSince !== null && $deletions !== []) {
                $items = array_merge($items, $deletions);
            }
        }

        return [
            'items' => $items,
            'pagination' => [
                'page' => (int) $paginator->currentPage(),
                'per_page' => (int) $paginator->perPage(),
                'total' => (int) $paginator->total(),
                'last_page' => (int) $paginator->lastPage(),
            ],
            'price_source' => $priceSource,
            'deletions' => $deletions,
            'stock_exposed' => $exposeBizbotFields,
            'catalog_boundary' => $exposeBizbotFields ? 'assigned' : 'reseller_portal_sellable',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findProduct(IntegrationGrant $grant, string $productUuid): ?array
    {
        [$company, $principal] = $this->resolveCatalogContext($grant);
        $exposeBizbotFields = $grant->hasScope('stock:read');

        $productUuid = trim($productUuid);
        if ($productUuid === '' || mb_strlen($productUuid) > 64) {
            throw ValidationException::withMessages([
                'product_uuid' => ['product_uuid is invalid.'],
            ]);
        }

        $eager = [
            'category',
            'variants',
            'images.file',
            'descriptions',
            'market.currency',
        ];
        if ($exposeBizbotFields) {
            $eager[] = 'supplier.company';
        }

        /** @var Product|null $product */
        $product = $this->sellableCatalogQuery($company, $principal)
            ->where('uuid', $productUuid)
            ->with($eager)
            ->first();

        if ($product === null) {
            return null;
        }

        $presented = $this->presenter->present($product, [
            'expose_bizbot_fields' => $exposeBizbotFields,
            'reseller_id' => (int) $principal->id,
        ]);

        return $this->stripInternalVariantFields([$presented])[0];
    }

    /**
     * @param  list<string>  $variantUuids
     * @return list<array{variant_uuid: string, available_qty: int, updated_at: string|null}>
     */
    public function stockForVariants(IntegrationGrant $grant, array $variantUuids): array
    {
        [$company, $principal] = $this->resolveCatalogContext($grant);

        $variantUuids = array_values(array_unique(array_filter(array_map(
            static fn ($uuid) => trim((string) $uuid),
            $variantUuids,
        ))));

        if ($variantUuids === []) {
            throw ValidationException::withMessages([
                'variant_uuids' => ['variant_uuids is required.'],
            ]);
        }

        if (count($variantUuids) > self::MAX_STOCK_VARIANTS) {
            throw ValidationException::withMessages([
                'variant_uuids' => ['variant_uuids may contain at most '.self::MAX_STOCK_VARIANTS.' values.'],
            ]);
        }

        $productIds = $this->sellableCatalogQuery($company, $principal)->pluck('id')->all();

        $variants = ProductVariant::query()
            ->whereIn('uuid', $variantUuids)
            ->whereIn('product_id', $productIds === [] ? [0] : $productIds)
            ->get()
            ->keyBy('uuid');

        $stocks = [];
        foreach ($variantUuids as $uuid) {
            $variant = $variants->get($uuid);
            if ($variant === null) {
                continue;
            }

            $stocks[] = [
                'variant_uuid' => (string) $variant->uuid,
                'available_qty' => $this->stockService->availableQuantityForVariant((int) $variant->id),
                'updated_at' => optional($variant->updated_at)?->toIso8601String(),
            ];
        }

        return $stocks;
    }

    public function fileBelongsToCatalog(IntegrationGrant $grant, string $fileUuid): bool
    {
        [$company, $principal] = $this->resolveCatalogContext($grant);

        $fileUuid = trim($fileUuid);
        if ($fileUuid === '') {
            return false;
        }

        $fileId = File::query()->where('uuid', $fileUuid)->value('id');
        if ($fileId === null) {
            return false;
        }

        $productIds = $this->sellableCatalogQuery($company, $principal)->pluck('id')->all();
        if ($productIds === []) {
            return false;
        }

        return ProductImage::query()
            ->where('file_id', $fileId)
            ->whereIn('product_id', $productIds)
            ->exists();
    }

    public function sellableProductIds(IntegrationGrant $grant): array
    {
        [$company, $principal] = $this->resolveCatalogContext($grant);

        return $this->sellableCatalogQuery($company, $principal)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return array{0: Company, 1: User}
     */
    public function resolveCatalogContext(IntegrationGrant $grant): array
    {
        $grant->loadMissing(['company', 'catalogPrincipal']);

        $company = $grant->company;
        if ($company === null || $company->trashed()) {
            throw new IntegrationAuthException(
                IntegrationErrorCode::GRANT_INVALID,
                'Authorization grant is invalid.',
                404,
            );
        }

        $companyStatus = $company->status instanceof CompanyStatus
            ? $company->status
            : CompanyStatus::tryFrom((string) $company->status);

        if ($companyStatus !== CompanyStatus::ACTIVE) {
            throw new IntegrationAuthException(
                IntegrationErrorCode::COMPANY_NOT_ACTIVE,
                'The reseller company is not active.',
                403,
            );
        }

        $principal = $grant->catalogPrincipal;
        if ($principal === null) {
            throw new IntegrationAuthException(
                IntegrationErrorCode::GRANT_INVALID,
                'Catalog principal is missing for this grant.',
                403,
            );
        }

        if ((int) $principal->company_id !== (int) $company->id) {
            throw new IntegrationAuthException(
                IntegrationErrorCode::GRANT_INVALID,
                'Catalog principal does not belong to the granted company.',
                403,
            );
        }

        return [$company, $principal];
    }

    private function sellableCatalogQuery(Company $company, User $principal): Builder
    {
        $allowedMarketIds = $company->allowedMarkets()
            ->pluck('markets.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $this->productEligibilityService
            ->scopeSellable(Product::query()->forReseller((int) $principal->id))
            ->when(
                $allowedMarketIds !== [],
                fn (Builder $query) => $query->whereIn('market_id', $allowedMarketIds),
                fn (Builder $query) => $query->whereRaw('1 = 0')
            );
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function resolveListPriceSource(array $items): string
    {
        $sources = [];
        foreach ($items as $item) {
            foreach ($item['variants'] ?? [] as $variant) {
                if (isset($variant['_price_source'])) {
                    $sources[] = (string) $variant['_price_source'];
                }
            }
        }

        $sources = array_values(array_unique($sources));
        if (count($sources) === 1) {
            return $sources[0];
        }

        return $sources === [] ? 'suggested_min' : 'mixed';
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function stripInternalVariantFields(array $items): array
    {
        foreach ($items as &$item) {
            if (! isset($item['variants']) || ! is_array($item['variants'])) {
                continue;
            }

            foreach ($item['variants'] as &$variant) {
                unset($variant['_price_source']);
            }
            unset($variant);
        }
        unset($item);

        return $items;
    }
}
