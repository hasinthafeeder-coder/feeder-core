<?php

namespace Feeder\Core\Services\ReorderDesk;

use Feeder\Core\Models\Country;
use Feeder\Core\Models\CustomerPhone;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\User;
use Feeder\Core\Support\CustomerPhoneNormalizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ReorderDeskSearchService
{
    public const PER_PAGE = 15;

    public function __construct(
        private readonly ReorderDeskAccess $access,
        private readonly CustomerPhoneNormalizer $phoneNormalizer,
    ) {}

    /**
     * @param  list<string>  $productUuids
     * @return array{
     *     assigned_products: Collection<int, Product>,
     *     results: LengthAwarePaginator|null,
     *     searched: bool
     * }
     */
    public function search(
        User $deskUser,
        ?string $phone,
        ?string $waybill,
        array $productUuids,
        int $page = 1,
    ): array {
        $account = $this->access->assertActiveDeskUser($deskUser);
        $assignedProducts = $this->assignedProducts($account->products()->with('variants')->get());
        $assignedIds = $assignedProducts->pluck('id')->map(fn ($id) => (int) $id)->all();

        $selectedIds = $this->resolveSelectedProductIds($assignedProducts, $productUuids);
        $filterIds = $selectedIds !== [] ? $selectedIds : $assignedIds;

        $phone = $phone !== null ? trim($phone) : '';
        $waybill = $waybill !== null ? trim($waybill) : '';

        if ($phone === '' && $waybill === '') {
            return [
                'assigned_products' => $assignedProducts,
                'results' => null,
                'searched' => false,
            ];
        }

        if ($phone !== '' && $waybill !== '') {
            throw ValidationException::withMessages([
                'search' => ['Search by phone number or waybill, not both.'],
            ]);
        }

        if ($filterIds === []) {
            return [
                'assigned_products' => $assignedProducts,
                'results' => Order::query()->whereRaw('1 = 0')->paginate(self::PER_PAGE),
                'searched' => true,
            ];
        }

        $supplierId = (int) $account->parent_supplier_user_id;
        $query = $this->baseOrderQuery($supplierId, $filterIds);

        if ($phone !== '') {
            $this->applyPhoneFilter($query, $phone, $deskUser);
        } else {
            $query->whereHas('shipment', function (Builder $shipment) use ($waybill, $supplierId): void {
                $shipment->where('supplier_id', $supplierId)
                    ->where('tracking_number', $waybill);
            });
        }

        $results = $query
            ->orderByDesc('orders.id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page)
            ->withQueryString();

        $results->setCollection(
            $results->getCollection()->map(
                fn (Order $order) => $this->presentOrder($order, $assignedIds)
            )
        );

        return [
            'assigned_products' => $assignedProducts,
            'results' => $results,
            'searched' => true,
        ];
    }

    public function findAuthorizedOrder(User $deskUser, string $orderUuid): Order
    {
        $account = $this->access->assertActiveDeskUser($deskUser);
        $assignedIds = $this->access->assignedProductIds($deskUser);

        $order = $this->baseOrderQuery((int) $account->parent_supplier_user_id, $assignedIds)
            ->where('orders.uuid', $orderUuid)
            ->first();

        if ($order === null) {
            abort(404);
        }

        return $order;
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return Collection<int, Product>
     */
    public function assignedProducts(Collection $products): Collection
    {
        return $products
            ->filter(fn (Product $product) => $product->deleted_at === null)
            ->values();
    }

    /**
     * @param  Collection<int, Product>  $assignedProducts
     * @param  list<string>  $productUuids
     * @return list<int>
     */
    public function resolveSelectedProductIds(Collection $assignedProducts, array $productUuids): array
    {
        $requested = array_values(array_unique(array_filter(array_map(
            static fn ($uuid) => is_string($uuid) ? trim($uuid) : '',
            $productUuids,
        ))));

        if ($requested === []) {
            return [];
        }

        $allowed = $assignedProducts->keyBy('uuid');
        $ids = [];

        foreach ($requested as $uuid) {
            $product = $allowed->get($uuid);

            if ($product === null) {
                throw ValidationException::withMessages([
                    'product_uuids' => ['One or more selected products are not assigned to this account.'],
                ]);
            }

            $ids[] = (int) $product->id;
        }

        return $ids;
    }

    /**
     * @param  list<int>  $assignedProductIds
     * @return array<string, mixed>
     */
    public function presentOrder(Order $order, array $assignedProductIds): array
    {
        $order->loadMissing(['items', 'address', 'shipment']);

        $items = $order->items
            ->filter(fn ($item) => in_array((int) $item->product_id, $assignedProductIds, true))
            ->values()
            ->map(fn ($item) => [
                'product_name' => $item->product_name_snapshot,
                'variant_name' => $item->variant_name_snapshot,
                'quantity' => (int) $item->quantity,
                'unit_selling_price' => (string) $item->unit_selling_price,
                'product_variant_id' => (int) $item->product_variant_id,
                'product_id' => (int) $item->product_id,
            ])
            ->all();

        return [
            'uuid' => $order->uuid,
            'order_number' => $order->order_number,
            'created_at' => optional($order->created_at)?->toDateTimeString(),
            'status' => $order->status?->value ?? (string) $order->status,
            'status_label' => $order->status?->label() ?? (string) $order->status,
            'customer_name' => $order->customer_name_snapshot,
            'primary_phone' => $order->primary_phone_snapshot,
            'secondary_phone' => $order->secondary_phone_snapshot,
            'address_line1' => $order->address?->line1,
            'address_line2' => $order->address?->line2,
            'city_name' => $order->address?->city_name,
            'district_name' => $order->address?->district_name,
            'postal_code' => $order->address?->postal_code,
            'full_address_text' => $order->address?->full_address_text,
            'waybill' => $order->shipment?->tracking_number,
            'discount_amount' => (string) $order->discount_amount,
            'courier_fee_amount' => (string) $order->courier_fee_amount,
            'items' => $items,
        ];
    }

    /**
     * @param  list<int>  $productIds
     */
    private function baseOrderQuery(int $supplierId, array $productIds): Builder
    {
        return Order::query()
            ->with(['items', 'address', 'shipment'])
            ->where('orders.supplier_id', $supplierId)
            ->whereHas('items', function (Builder $items) use ($productIds): void {
                $items->whereIn('product_id', $productIds);
            });
    }

    private function applyPhoneFilter(Builder $query, string $phone, User $deskUser): void
    {
        $country = $this->countryForDeskUser($deskUser);
        $normalized = null;

        try {
            $normalized = $this->phoneNormalizer->normalize($phone, $country);
        } catch (\InvalidArgumentException) {
            $normalized = null;
        }

        $customerIds = [];

        if (is_string($normalized) && $normalized !== '') {
            $customerIds = CustomerPhone::query()
                ->where('country_id', $country->id)
                ->where('normalized_phone', $normalized)
                ->pluck('customer_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        $candidates = $this->phoneCandidates($phone, $normalized);

        $query->where(function (Builder $inner) use ($customerIds, $candidates): void {
            if ($customerIds !== []) {
                $inner->whereIn('orders.customer_id', $customerIds);
            } else {
                $inner->whereRaw('1 = 0');
            }

            if ($candidates !== []) {
                $inner->orWhereIn('orders.primary_phone_snapshot', $candidates)
                    ->orWhereIn('orders.secondary_phone_snapshot', $candidates);
            }
        });
    }

    /**
     * @return list<string>
     */
    private function phoneCandidates(string $raw, ?string $normalized): array
    {
        $candidates = [trim($raw)];

        if (is_string($normalized) && $normalized !== '') {
            $candidates[] = $normalized;

            if (str_starts_with($normalized, '0') && strlen($normalized) === 10) {
                $candidates[] = '94'.substr($normalized, 1);
                $candidates[] = '+94'.substr($normalized, 1);
            }
        }

        return array_values(array_unique(array_filter($candidates)));
    }

    private function countryForDeskUser(User $deskUser): Country
    {
        $deskUser->loadMissing(['company.operationMarket.country', 'reorderDeskAccount.parentSupplier.company.operationMarket.country']);

        $market = $deskUser->company?->operationMarket
            ?? $deskUser->reorderDeskAccount?->parentSupplier?->company?->operationMarket;

        if ($market instanceof Market && $market->country !== null) {
            return $market->country;
        }

        $country = Country::query()->where('iso_code', 'LK')->first();

        if ($country === null) {
            throw ValidationException::withMessages([
                'phone' => ['Phone search is unavailable because the supplier market country is not configured.'],
            ]);
        }

        return $country;
    }
}
