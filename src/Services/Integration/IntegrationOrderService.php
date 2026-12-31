<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\OrderType;
use Feeder\Core\Enums\StockReservationStatus;
use Feeder\Core\Exceptions\ConflictingCustomerIdentityException;
use Feeder\Core\Exceptions\DuplicateOrderWarningException;
use Feeder\Core\Exceptions\Integration\IntegrationOrderException;
use Feeder\Core\Models\IntegrationGrant;
use Feeder\Core\Models\IntegrationOrderSubmission;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\OrderComment;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\StockReservation;
use Feeder\Core\Enums\OrderCommentContextType;
use Feeder\Core\Services\Order\OrderService;
use Feeder\Core\Services\ProductEligibilityService;
use Feeder\Core\Services\StockService;
use Feeder\Core\Services\Storefront\StorefrontCourierChargeResolver;
use Feeder\Core\Services\UuidService;
use Feeder\Core\Support\CustomerPhoneNormalizer;
use Feeder\Core\Support\Integration\IntegrationDatabaseErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class IntegrationOrderService
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 50;

    public function __construct(
        private readonly SelloraCatalogService $catalogService,
        private readonly IntegrationCatalogPriceResolver $priceResolver,
        private readonly OrderService $orderService,
        private readonly ProductEligibilityService $productEligibilityService,
        private readonly StockService $stockService,
        private readonly StorefrontCourierChargeResolver $courierChargeResolver,
        private readonly CustomerPhoneNormalizer $phoneNormalizer,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{order: array<string, mixed>, replayed: bool}
     */
    public function create(IntegrationGrant $grant, array $payload, string $idempotencyKey): array
    {
        $idempotencyKey = trim($idempotencyKey);
        if (strlen($idempotencyKey) < 8 || strlen($idempotencyKey) > 191) {
            throw IntegrationOrderException::validation('Idempotency-Key must be between 8 and 191 characters.');
        }

        $fingerprint = $this->fingerprint($payload);

        return DB::transaction(function () use ($grant, $payload, $idempotencyKey, $fingerprint) {
            $existing = IntegrationOrderSubmission::query()
                ->where('integration_grant_id', $grant->id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ((string) $existing->request_fingerprint !== $fingerprint) {
                    throw IntegrationOrderException::idempotencyConflict();
                }

                $order = Order::query()->with(['items', 'statusHistories', 'stockReservations'])->find($existing->order_id);
                if ($order === null) {
                    throw IntegrationOrderException::validation('The previous order submission could not be loaded.');
                }

                return [
                    'order' => $this->present($order, $existing),
                    'replayed' => true,
                ];
            }

            try {
                $submission = IntegrationOrderSubmission::query()->create([
                    'uuid' => 'ios_'.Str::lower(UuidService::generate(16)),
                    'integration_grant_id' => $grant->id,
                    'company_id' => $grant->company_id,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                    'external_order_id' => $this->normalizeExternalOrderId($payload['external_order_id'] ?? null),
                    'order_id' => null,
                    'status' => 'processing',
                ]);
            } catch (QueryException $exception) {
                if (! IntegrationDatabaseErrors::isUniqueViolation($exception)) {
                    throw $exception;
                }

                $raced = IntegrationOrderSubmission::query()
                    ->where('integration_grant_id', $grant->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($raced === null) {
                    throw $exception;
                }

                if ((string) $raced->request_fingerprint !== $fingerprint) {
                    throw IntegrationOrderException::idempotencyConflict();
                }

                $order = Order::query()->with(['items', 'statusHistories', 'stockReservations'])->find($raced->order_id);
                if ($order === null) {
                    throw IntegrationOrderException::validation('The previous order submission could not be loaded.');
                }

                return [
                    'order' => $this->present($order, $raced),
                    'replayed' => true,
                ];
            }

            $order = $this->createReservedOrder($grant, $payload);

            $submission->forceFill([
                'order_id' => $order->id,
                'status' => 'completed',
            ])->save();

            return [
                'order' => $this->present($order->fresh(['items', 'statusHistories', 'stockReservations']), $submission->fresh()),
                'replayed' => false,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function find(IntegrationGrant $grant, string $orderUuid): array
    {
        $orderUuid = trim($orderUuid);
        $submission = IntegrationOrderSubmission::query()
            ->where('integration_grant_id', $grant->id)
            ->where('company_id', $grant->company_id)
            ->whereHas('order', fn ($query) => $query->where('uuid', $orderUuid))
            ->first();

        if ($submission === null || $submission->order_id === null) {
            throw IntegrationOrderException::notFound('Order is not available for this grant.');
        }

        $order = Order::query()
            ->with(['items', 'statusHistories', 'stockReservations'])
            ->where('id', $submission->order_id)
            ->where('reseller_company_id', $grant->company_id)
            ->first();

        if ($order === null) {
            throw IntegrationOrderException::notFound('Order is not available for this grant.');
        }

        return $this->present($order, $submission, includeHistory: true);
    }

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array<string, int>}
     */
    public function listUpdatedSince(IntegrationGrant $grant, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE);
        if ($perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw IntegrationOrderException::validation('per_page must be between 1 and '.self::MAX_PER_PAGE.'.');
        }

        $query = Order::query()
            ->with(['items', 'statusHistories', 'stockReservations'])
            ->where('reseller_company_id', $grant->company_id)
            ->whereIn('id', IntegrationOrderSubmission::query()
                ->where('integration_grant_id', $grant->id)
                ->whereNotNull('order_id')
                ->select('order_id'));

        $updatedSince = $filters['updated_since'] ?? null;
        if (is_string($updatedSince) && trim($updatedSince) !== '') {
            try {
                $since = Carbon::parse($updatedSince);
            } catch (Throwable) {
                throw IntegrationOrderException::validation('updated_since must be a valid ISO-8601 datetime.');
            }

            $query->where('updated_at', '>=', $since);
        }

        $paginator = $query->orderBy('id')->paginate($perPage, ['*'], 'page', $page);

        $submissions = IntegrationOrderSubmission::query()
            ->where('integration_grant_id', $grant->id)
            ->whereIn('order_id', collect($paginator->items())->pluck('id'))
            ->get()
            ->keyBy('order_id');

        $items = collect($paginator->items())
            ->map(fn (Order $order) => $this->present($order, $submissions->get($order->id), includeHistory: true))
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
     * @param  array<string, mixed>  $payload
     */
    private function createReservedOrder(IntegrationGrant $grant, array $payload): Order
    {
        [$company, $principal] = $this->catalogService->resolveCatalogContext($grant);

        $itemsInput = $payload['items'] ?? null;
        if (! is_array($itemsInput) || $itemsInput === []) {
            throw IntegrationOrderException::validation('At least one order item is required.');
        }

        $resolvedLines = [];
        $supplierIds = [];
        $marketIds = [];
        $totalWeight = 0.0;

        foreach ($itemsInput as $index => $item) {
            if (! is_array($item)) {
                throw IntegrationOrderException::validation('Each item must be an object.');
            }

            $variantUuid = trim((string) ($item['variant_uuid'] ?? ''));
            $quantity = (int) ($item['quantity'] ?? 0);
            if ($variantUuid === '' || $quantity < 1) {
                throw IntegrationOrderException::validation('Each item requires variant_uuid and a quantity of at least 1.');
            }

            $variant = ProductVariant::query()->with(['product.market.country', 'product.supplier'])->where('uuid', $variantUuid)->first();
            if ($variant === null || $variant->product === null) {
                throw IntegrationOrderException::notFound('A requested variant is not available in this catalog.');
            }

            $catalogProduct = $this->catalogService->findProduct($grant, (string) $variant->product->uuid);
            if ($catalogProduct === null) {
                throw IntegrationOrderException::notFound('A requested variant is not available in this catalog.');
            }

            $this->productEligibilityService->assertVariantSellable($variant, 'items.'.$index.'.variant_uuid');

            $submittedPrice = $item['unit_selling_price'] ?? null;
            if (! is_numeric($submittedPrice)) {
                throw IntegrationOrderException::validation('unit_selling_price must be a decimal amount.');
            }

            try {
                $unitPrice = $this->priceResolver->assertMatches(
                    $variant->product,
                    $variant,
                    (int) $principal->id,
                    (float) $submittedPrice,
                );
            } catch (InvalidArgumentException) {
                throw IntegrationOrderException::validation('unit_selling_price does not match the reseller selling price.');
            }

            $supplierIds[] = (int) $variant->product->supplier_id;
            $marketIds[] = (int) $variant->product->market_id;
            $unitWeight = round((float) ($variant->weight ?? 0), 3);
            $totalWeight += $unitWeight * $quantity;

            $resolvedLines[] = [
                'variant' => $variant,
                'quantity' => $quantity,
                'unit_selling_price' => $unitPrice,
            ];
        }

        $supplierIds = array_values(array_unique($supplierIds));
        if (count($supplierIds) !== 1) {
            throw IntegrationOrderException::validation('An order may contain items from only one supplier.');
        }

        $marketIds = array_values(array_unique($marketIds));
        if (count($marketIds) !== 1) {
            throw IntegrationOrderException::validation('An order may contain items from only one market.');
        }

        $firstVariant = $resolvedLines[0]['variant'];
        $market = $firstVariant->product->market;
        if ($market === null || $market->country_id === null) {
            throw IntegrationOrderException::validation('The product market is unavailable for ordering.');
        }

        $countryId = (int) $market->country_id;
        $customerName = trim((string) ($payload['customer_name'] ?? ''));
        $primaryPhone = trim((string) ($payload['primary_phone'] ?? ''));
        $secondaryPhone = isset($payload['secondary_phone']) ? trim((string) $payload['secondary_phone']) : '';
        $address = is_array($payload['address'] ?? null) ? $payload['address'] : [];
        $line1 = trim((string) ($address['line1'] ?? ''));
        $cityName = trim((string) ($address['city_name'] ?? ''));

        if ($customerName === '' || $primaryPhone === '' || $line1 === '' || $cityName === '') {
            throw IntegrationOrderException::validation('customer_name, primary_phone, address.line1 and address.city_name are required.');
        }

        try {
            $this->phoneNormalizer->normalize($primaryPhone, $market->country ?? $market->country()->firstOrFail());
            if ($secondaryPhone !== '') {
                $this->phoneNormalizer->normalize($secondaryPhone, $market->country ?? $market->country()->firstOrFail());
            }
        } catch (Throwable) {
            throw IntegrationOrderException::validation('A phone number is invalid.');
        }

        $courierFee = $this->courierChargeResolver->resolveForSupplierMarket(
            $supplierIds[0],
            (int) $market->id,
            round($totalWeight, 3),
        );

        $createPayload = [
            'source' => OrderSource::API,
            'order_type' => OrderType::NEW,
            'market_id' => (int) $market->id,
            'reseller_id' => (int) $principal->id,
            'reseller_company_id' => (int) $company->id,
            'supplier_id' => $supplierIds[0],
            'created_by' => (int) $principal->id,
            'available_in_pool' => true,
            'cca_id' => null,
            'customer' => [
                'display_name' => $customerName,
                'primary_country_id' => $countryId,
                'primary_phone' => $primaryPhone,
                'primary_phone_country_id' => $countryId,
                'secondary_phone' => $secondaryPhone !== '' ? $secondaryPhone : null,
                'secondary_phone_country_id' => $secondaryPhone !== '' ? $countryId : null,
            ],
            'address' => [
                'recipient_name' => $customerName,
                'line1' => $line1,
                'line2' => $address['line2'] ?? null,
                'city_name' => $cityName,
                'district_name' => $address['district_name'] ?? null,
                'postal_code' => $address['postal_code'] ?? null,
                'country_id' => $countryId,
                'full_address_text' => trim($line1.' '.$cityName),
            ],
            'items' => array_map(static fn (array $line) => [
                'product_variant_id' => (int) $line['variant']->id,
                'quantity' => (int) $line['quantity'],
                'unit_selling_price' => $line['unit_selling_price'],
            ], $resolvedLines),
            'discount_amount' => 0,
            'courier_fee_amount' => $courierFee,
            'duplicate_warning_overridden' => true,
            'after_hours_warning_shown' => false,
        ];

        try {
            $order = $this->orderService->create($createPayload);
        } catch (ConflictingCustomerIdentityException) {
            throw IntegrationOrderException::validation('The two phone numbers belong to different known customers.');
        } catch (DuplicateOrderWarningException) {
            throw IntegrationOrderException::validation('A duplicate order warning blocked creation.');
        } catch (ValidationException $exception) {
            throw IntegrationOrderException::validation('Request validation failed.', $exception->errors());
        }

        $this->reserveStock($order, (int) $principal->id);

        $note = trim((string) ($payload['customer_note'] ?? ''));
        if ($note !== '') {
            OrderComment::query()->create([
                'order_id' => $order->id,
                'customer_id' => $order->customer_id,
                'author_user_id' => $principal->id,
                'author_company_id' => $company->id,
                'context_type' => OrderCommentContextType::CUSTOMER,
                'body' => substr($note, 0, 2000),
            ]);
        }

        return $order->fresh(['items', 'statusHistories', 'stockReservations']) ?? $order;
    }

    private function reserveStock(Order $order, int $actorUserId): void
    {
        $order->loadMissing('items');
        $variantIds = $order->items->pluck('product_variant_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        ProductVariant::query()
            ->whereIn('id', $variantIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $available = $this->stockService->availableQuantitiesForVariants($variantIds);
        $shortages = [];

        foreach ($order->items as $item) {
            $variantId = (int) $item->product_variant_id;
            $needed = (int) $item->quantity;
            $have = (int) ($available[$variantId] ?? 0);

            if ($have < $needed) {
                $shortages[] = [
                    'product_variant_id' => $variantId,
                    'required' => $needed,
                    'available' => $have,
                ];
            }

            $available[$variantId] = $have - $needed;
        }

        if ($shortages !== []) {
            throw IntegrationOrderException::stockUnavailable(['shortages' => $shortages]);
        }

        foreach ($order->items as $item) {
            StockReservation::query()->create([
                'order_id' => $order->id,
                'order_item_id' => $item->id,
                'product_variant_id' => $item->product_variant_id,
                'quantity' => (int) $item->quantity,
                'status' => StockReservationStatus::ACTIVE,
                'reserved_by' => $actorUserId,
                'reserved_at' => now(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Order $order, ?IntegrationOrderSubmission $submission, bool $includeHistory = false): array
    {
        $status = $order->status instanceof OrderStatus ? $order->status->value : (string) $order->status;
        $reserved = $order->stockReservations
            ->contains(fn (StockReservation $reservation) => $reservation->status === StockReservationStatus::ACTIVE
                || (string) $reservation->status === StockReservationStatus::ACTIVE->value);

        $payload = [
            'order_uuid' => $order->uuid,
            'order_number' => $order->order_number,
            'external_order_id' => $submission?->external_order_id,
            'status' => $status,
            'currency_code' => (string) $order->currency_code_snapshot,
            'items_subtotal' => number_format((float) $order->items_subtotal, 2, '.', ''),
            'courier_fee_amount' => number_format((float) $order->courier_fee_amount, 2, '.', ''),
            'customer_payable_amount' => number_format((float) $order->customer_payable_amount, 2, '.', ''),
            'reserved' => $reserved,
            'created_at' => optional($order->created_at)?->toIso8601String(),
        ];

        if ($includeHistory) {
            $payload['updated_at'] = optional($order->updated_at)?->toIso8601String();
            $payload['status_history'] = $order->statusHistories
                ->map(static function ($history) {
                    $from = $history->from_status instanceof OrderStatus
                        ? $history->from_status->value
                        : ($history->from_status !== null ? (string) $history->from_status : null);
                    $to = $history->to_status instanceof OrderStatus
                        ? $history->to_status->value
                        : (string) $history->to_status;

                    return [
                        'from_status' => $from,
                        'to_status' => $to,
                        'changed_at' => optional($history->created_at)?->toIso8601String(),
                    ];
                })
                ->values()
                ->all();
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fingerprint(array $payload): string
    {
        $canonical = [
            'external_order_id' => $this->normalizeExternalOrderId($payload['external_order_id'] ?? null),
            'customer_name' => trim((string) ($payload['customer_name'] ?? '')),
            'primary_phone' => trim((string) ($payload['primary_phone'] ?? '')),
            'secondary_phone' => isset($payload['secondary_phone']) ? trim((string) $payload['secondary_phone']) : null,
            'address' => $payload['address'] ?? null,
            'items' => $payload['items'] ?? null,
            'customer_note' => $payload['customer_note'] ?? null,
        ];

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    private function normalizeExternalOrderId(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : substr($trimmed, 0, 191);
    }
}
