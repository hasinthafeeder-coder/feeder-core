<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\IntegrationErrorCode;
use Feeder\Core\Exceptions\Integration\IntegrationAuthException;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\IntegrationGrant;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\User;
use Feeder\Core\Services\ProductEligibilityService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Read-only sellable catalog for Sellora, scoped by grant catalog principal.
 *
 * Mirrors reseller portal sellable set: ProductEligibilityService + supplier
 * assignment (forReseller) + company allowed markets. Does not require web_visible.
 */
class SelloraCatalogService
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 50;

    public function __construct(
        private readonly ProductEligibilityService $productEligibilityService,
        private readonly SelloraCatalogPresenter $presenter,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array<string, int>}
     */
    public function listProducts(IntegrationGrant $grant, array $filters): array
    {
        [$company, $principal] = $this->resolveCatalogContext($grant);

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

        $updatedSince = $filters['updated_since'] ?? null;
        if (is_string($updatedSince) && trim($updatedSince) !== '') {
            try {
                $since = Carbon::parse($updatedSince);
            } catch (\Throwable) {
                throw ValidationException::withMessages([
                    'updated_since' => ['updated_since must be a valid ISO-8601 datetime.'],
                ]);
            }

            $query->where('updated_at', '>=', $since);
        }

        /** @var LengthAwarePaginator $paginator */
        $paginator = $query
            ->with([
                'category',
                'variants',
                'images.file',
                'descriptions',
                'market.currency',
            ])
            ->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $items = collect($paginator->items())
            ->map(fn (Product $product) => $this->presenter->present($product))
            ->values()
            ->all();

        return [
            'items' => $items,
            'pagination' => [
                'page' => (int) $paginator->currentPage(),
                'per_page' => (int) $paginator->perPage(),
                'total' => (int) $paginator->total(),
                'last_page' => (int) $paginator->lastPage(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findProduct(IntegrationGrant $grant, string $productUuid): ?array
    {
        [$company, $principal] = $this->resolveCatalogContext($grant);

        $productUuid = trim($productUuid);
        if ($productUuid === '' || mb_strlen($productUuid) > 64) {
            throw ValidationException::withMessages([
                'product_uuid' => ['product_uuid is invalid.'],
            ]);
        }

        /** @var Product|null $product */
        $product = $this->sellableCatalogQuery($company, $principal)
            ->where('uuid', $productUuid)
            ->with([
                'category',
                'variants',
                'images.file',
                'descriptions',
                'market.currency',
            ])
            ->first();

        if ($product === null) {
            return null;
        }

        return $this->presenter->present($product);
    }

    /**
     * @return array{0: Company, 1: User}
     */
    private function resolveCatalogContext(IntegrationGrant $grant): array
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
}
