<?php

namespace Feeder\Core\Services\ReorderDesk;

use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderType;
use Feeder\Core\Exceptions\ConflictingCustomerIdentityException;
use Feeder\Core\Exceptions\DuplicateOrderWarningException;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Order\DraftOrderCourierBookingService;
use Feeder\Core\Services\Order\OrderCourierLookupService;
use Feeder\Core\Services\Order\OrderService;
use Feeder\Core\Services\ProductEligibilityService;
use Feeder\Core\Support\ResellerProductPricing;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ReorderDeskOrderService
{
    private const LOCK_SECONDS = 120;

    private const IDEMPOTENCY_TTL_SECONDS = 600;

    public function __construct(
        private readonly ReorderDeskAccess $access,
        private readonly ReorderDeskSearchService $searchService,
        private readonly ReorderDeskResellerResolver $resellerResolver,
        private readonly ReorderDeskCourierResolver $courierResolver,
        private readonly OrderService $orderService,
        private readonly OrderCourierLookupService $courierLookupService,
        private readonly DraftOrderCourierBookingService $draftCourierBookingService,
        private readonly ProductEligibilityService $productEligibilityService,
        private readonly CacheRepository $cache,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function reorderForm(User $deskUser, string $orderUuid): array
    {
        $order = $this->searchService->findAuthorizedOrder($deskUser, $orderUuid);
        $assignedIds = $this->access->assignedProductIds($deskUser);
        $presented = $this->searchService->presentOrder($order, $assignedIds);

        $order->loadMissing(['items.variant.product']);

        $lines = [];
        foreach ($order->items as $item) {
            if (! in_array((int) $item->product_id, $assignedIds, true)) {
                continue;
            }

            $variant = $item->variant;
            $product = $variant?->product;
            $lines[] = [
                'product_uuid' => $product?->uuid,
                'product_name' => $item->product_name_snapshot,
                'variant_uuid' => $variant?->uuid,
                'variant_name' => $item->variant_name_snapshot,
                'quantity' => (int) $item->quantity,
                'unit_selling_price' => (string) $item->unit_selling_price,
                'price_locked' => (bool) ($product?->price_locked ?? true),
                'suggested_price_min' => $variant?->suggested_price_min,
                'suggested_price_max' => $variant?->suggested_price_max,
            ];
        }

        $presented['lines'] = $lines;

        return $presented;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{order: Order, replayed: bool}
     */
    public function createReorder(User $deskUser, string $orderUuid, array $input): array
    {
        $original = $this->searchService->findAuthorizedOrder($deskUser, $orderUuid);

        return $this->create($deskUser, $input, $original);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{order: Order, replayed: bool}
     */
    public function createNew(User $deskUser, array $input): array
    {
        return $this->create($deskUser, $input, null);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{order: Order, replayed: bool}
     */
    private function create(User $deskUser, array $input, ?Order $original): array
    {
        $this->access->assertActiveDeskUser($deskUser);

        if (! $deskUser->hasPermission(ReorderDeskAccess::PERMISSION_CREATE)) {
            abort(403);
        }

        $idempotencyKey = trim((string) ($input['idempotency_key'] ?? ''));
        if ($idempotencyKey === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => ['A submission key is required.'],
            ]);
        }

        $lock = $this->lockProvider()->lock($this->lockName($deskUser, $idempotencyKey), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'order' => ['This order submission is already being processed. Please wait a moment.'],
            ])->status(409);
        }

        try {
            $previous = $this->previousResult($deskUser, $idempotencyKey);
            if ($previous !== null) {
                $previous->loadMissing('shipment');

                if ($previous->hasBookedShipment()) {
                    return ['order' => $previous, 'replayed' => true];
                }

                $booked = $this->bookCreatedOrder($deskUser, $previous);
                $this->storeResult($deskUser, $idempotencyKey, $booked, true);

                return ['order' => $booked, 'replayed' => false];
            }

            $order = $this->persist($deskUser, $input, $original);
            $this->storeResult($deskUser, $idempotencyKey, $order, false);

            $booked = $this->bookCreatedOrder($deskUser, $order);
            $this->storeResult($deskUser, $idempotencyKey, $booked, true);

            Log::info('Manufacturer reorder desk order booked', [
                'desk_user_id' => $deskUser->id,
                'order_id' => $booked->id,
                'order_number' => $booked->order_number,
                'source_order_id' => $original?->id,
                'reseller_id' => $booked->reseller_id,
                'tracking_number' => $booked->shipment?->tracking_number,
            ]);

            return ['order' => $booked, 'replayed' => false];
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function persist(User $deskUser, array $input, ?Order $original): Order
    {
        $supplierId = $this->access->parentSupplierId($deskUser);
        $assignedIds = $this->access->assignedProductIds($deskUser);
        $variant = $this->resolveAuthorizedVariant($deskUser, $input, $assignedIds, $supplierId);
        $product = $variant->product;
        $market = Market::query()->with('country')->findOrFail((int) $product->market_id);

        if ($original !== null && (int) $original->market_id !== (int) $market->id) {
            throw ValidationException::withMessages([
                'product_uuid' => ['The selected product market does not match the original order.'],
            ]);
        }

        $assignment = $original !== null
            ? $this->resellerResolver->resolveForReorder($original, $supplierId, (int) $market->id)
            : $this->resellerResolver->resolveForNewOrder($supplierId, (int) $market->id);

        $quantity = (int) ($input['quantity'] ?? 0);
        if ($quantity < 1) {
            throw ValidationException::withMessages([
                'quantity' => ['Quantity must be a positive integer.'],
            ]);
        }

        $selectedPrice = array_key_exists('selected_selling_price', $input) && $input['selected_selling_price'] !== null && $input['selected_selling_price'] !== ''
            ? (float) $input['selected_selling_price']
            : null;

        $priceLocked = (bool) $product->price_locked;

        if (! $priceLocked && $selectedPrice === null && $original !== null) {
            $originalItem = $original->items->firstWhere('product_variant_id', $variant->id);
            if ($originalItem !== null) {
                $selectedPrice = (float) $originalItem->unit_selling_price;
            }
        }

        if (! $priceLocked && $selectedPrice === null) {
            $selectedPrice = ResellerProductPricing::defaultCustomerUnitPrice($variant, false);
        }

        try {
            $unitSellingPrice = ResellerProductPricing::customerUnitPrice($variant, $priceLocked, $selectedPrice);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'selected_selling_price' => ['The selling price is not valid for the selected product.'],
            ]);
        }

        $countryId = (int) $market->country_id;
        $customerName = trim((string) ($input['customer_name'] ?? ''));
        $secondaryPhone = isset($input['secondary_phone']) ? trim((string) $input['secondary_phone']) : null;
        if ($secondaryPhone === '') {
            $secondaryPhone = null;
        }

        $addressLine1 = trim((string) ($input['address_line1'] ?? ''));
        $cityName = trim((string) ($input['city_name'] ?? ''));
        $districtName = filled($input['district_name'] ?? null) ? trim((string) $input['district_name']) : null;

        if (($districtName === null || $districtName === '') && $original !== null) {
            $original->loadMissing('address');
            $districtName = filled($original->address?->district_name)
                ? trim((string) $original->address->district_name)
                : null;
        }

        $courier = $this->courierResolver->resolve(
            $supplierId,
            (int) $market->id,
            $districtName,
            $cityName,
            $original,
        );

        $itemsSubtotal = round($unitSellingPrice * $quantity, 2);
        $totalWeight = round((float) ($variant->weight ?? 0) * $quantity, 3);
        $feePreview = $this->courierLookupService->feePreviewForSupplierMarket(
            $supplierId,
            (int) $market->id,
            $courier['draft_courier_id'],
            $totalWeight,
            $itemsSubtotal,
            0,
        );

        $payload = [
            'source' => OrderSource::MANUAL,
            'order_type' => $original !== null ? OrderType::REORDER : OrderType::NEW,
            'market_id' => (int) $market->id,
            'reseller_id' => (int) $assignment['reseller']->id,
            'reseller_company_id' => (int) $assignment['company_id'],
            'supplier_id' => $supplierId,
            'created_by' => (int) $deskUser->id,
            'available_in_pool' => false,
            'cca_id' => null,
            'draft_courier_id' => $courier['draft_courier_id'],
            'draft_courier_service_id' => $courier['draft_courier_service_id'],
            'draft_courier_city_id' => $courier['draft_courier_city_id'],
            'customer' => [
                'display_name' => $customerName,
                'primary_country_id' => $countryId,
                'primary_phone' => trim((string) ($input['primary_phone'] ?? '')),
                'primary_phone_country_id' => $countryId,
                'secondary_phone' => $secondaryPhone,
                'secondary_phone_country_id' => $secondaryPhone !== null ? $countryId : null,
            ],
            'address' => [
                'recipient_name' => $customerName,
                'line1' => $addressLine1,
                'line2' => filled($input['address_line2'] ?? null) ? trim((string) $input['address_line2']) : null,
                'city_name' => $courier['city_name'],
                'district_name' => $courier['district_name'],
                'postal_code' => filled($input['postal_code'] ?? null) ? trim((string) $input['postal_code']) : null,
                'country_id' => $countryId,
                'full_address_text' => $addressLine1,
            ],
            'items' => [[
                'product_variant_id' => (int) $variant->id,
                'quantity' => $quantity,
                'unit_selling_price' => $unitSellingPrice,
            ]],
            'discount_amount' => 0,
            'courier_fee_amount' => (float) $feePreview['courier_fee_amount'],
            'duplicate_warning_overridden' => (bool) ($input['duplicate_warning_overridden'] ?? false),
            'after_hours_warning_shown' => false,
        ];

        if ($original !== null) {
            $payload['duplicate_reference_order_id'] = (int) $original->id;
        }

        try {
            return $this->orderService->create($payload);
        } catch (ConflictingCustomerIdentityException) {
            throw ValidationException::withMessages([
                'primary_phone' => ['The primary and secondary phone numbers belong to different customers.'],
            ]);
        } catch (DuplicateOrderWarningException $exception) {
            throw $exception;
        }
    }

    private function bookCreatedOrder(User $deskUser, Order $order): Order
    {
        $order->loadMissing('shipment');

        if ($order->hasBookedShipment()) {
            return $order->fresh(['items', 'address', 'shipment']);
        }

        if (
            $order->draft_courier_id === null
            || $order->draft_courier_service_id === null
            || $order->draft_courier_city_id === null
        ) {
            throw ValidationException::withMessages([
                'booking' => ['Courier booking requires a saved courier, service, and city. The order remains Pending and was not booked.'],
            ]);
        }

        try {
            $this->draftCourierBookingService->book(
                $order,
                (int) $order->draft_courier_id,
                (int) $order->draft_courier_service_id,
                (int) $order->draft_courier_city_id,
                (int) $deskUser->id,
                (int) $order->reseller_company_id,
            );
        } catch (Throwable $exception) {
            try {
                $this->draftCourierBookingService->recordFailure($order, $exception, (int) $deskUser->id);
            } catch (Throwable $recordException) {
                report($recordException);
            }

            if ($exception instanceof ValidationException) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'booking' => [
                    'Courier booking failed. The order was saved as Pending and no shipment was created. '
                    .'Contact support before retrying if the courier may have accepted the request.',
                ],
            ]);
        }

        $booked = $order->fresh(['items', 'address', 'shipment']);

        if ($booked === null || ! $booked->hasBookedShipment()) {
            throw ValidationException::withMessages([
                'booking' => ['Courier booking did not persist a shipment. The order remains Pending and was not booked.'],
            ]);
        }

        return $booked;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<int>  $assignedIds
     */
    private function resolveAuthorizedVariant(
        User $deskUser,
        array $input,
        array $assignedIds,
        int $supplierId,
    ): ProductVariant {
        unset($deskUser);

        $productUuid = trim((string) ($input['product_uuid'] ?? ''));
        $variantUuid = trim((string) ($input['variant_uuid'] ?? ''));

        if ($productUuid === '' || $variantUuid === '') {
            throw ValidationException::withMessages([
                'product_uuid' => ['Select an assigned product and variant.'],
            ]);
        }

        $variant = ProductVariant::query()
            ->with('product')
            ->where('uuid', $variantUuid)
            ->first();

        if (
            $variant === null
            || $variant->product === null
            || (string) $variant->product->uuid !== $productUuid
            || (int) $variant->product->supplier_id !== $supplierId
            || ! in_array((int) $variant->product_id, $assignedIds, true)
        ) {
            throw ValidationException::withMessages([
                'product_uuid' => ['The selected product is not available for this account.'],
            ]);
        }

        $this->productEligibilityService->assertVariantSellable($variant, 'variant_uuid');

        return $variant;
    }

    private function lockProvider(): LockProvider
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The cache store does not support locks.');
        }

        return $store;
    }

    private function lockName(User $deskUser, string $idempotencyKey): string
    {
        return 'reorder-desk:'.$deskUser->id.':'.$idempotencyKey;
    }

    private function previousResult(User $deskUser, string $idempotencyKey): ?Order
    {
        $cached = $this->cache->get($this->resultKey($deskUser, $idempotencyKey));

        if (! is_array($cached) || empty($cached['order_id'])) {
            return null;
        }

        return Order::query()->with(['items', 'address', 'shipment'])->find((int) $cached['order_id']);
    }

    private function storeResult(User $deskUser, string $idempotencyKey, Order $order, bool $booked): void
    {
        try {
            $this->cache->put(
                $this->resultKey($deskUser, $idempotencyKey),
                [
                    'order_id' => $order->id,
                    'booked' => $booked,
                ],
                self::IDEMPOTENCY_TTL_SECONDS,
            );
        } catch (Throwable $exception) {
            Log::warning('Reorder desk idempotency result could not be cached', [
                'desk_user_id' => $deskUser->id,
                'order_id' => $order->id,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function resultKey(User $deskUser, string $idempotencyKey): string
    {
        return 'reorder-desk-result:'.$deskUser->id.':'.$idempotencyKey;
    }
}
