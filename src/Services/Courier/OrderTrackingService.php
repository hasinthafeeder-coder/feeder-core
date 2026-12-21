<?php

namespace Feeder\Core\Services\Courier;

use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Shipment;
use Illuminate\Validation\ValidationException;

/**
 * Shared order tracking eligibility & live lookup service.
 *
 * Uses the order's authoritative shipment, tracking_number, and courier assignment.
 * Never mutates ERP order lifecycle statuses.
 */
class OrderTrackingService
{
    public function __construct(
        private readonly CourierTrackingAdapterResolver $adapterResolver,
    ) {
    }

    /**
     * @return list<OrderStatus>
     */
    public function eligibleOrderStatuses(): array
    {
        return [
            OrderStatus::DISPATCHED,
            OrderStatus::DELIVERED,
            OrderStatus::RETURNED,
        ];
    }

    public function canTrackOrder(Order $order): bool
    {
        $status = $this->resolveOrderStatus($order);

        if ($status === null || ! in_array($status, $this->eligibleOrderStatuses(), true)) {
            return false;
        }

        $order->loadMissing('shipment.courier');
        $shipment = $order->shipment;

        if (! $shipment instanceof Shipment) {
            return false;
        }

        if (trim((string) $shipment->tracking_number) === '') {
            return false;
        }

        $courier = $shipment->courier;

        return $courier instanceof Courier && $this->adapterResolver->supports($courier);
    }

    /**
     * Retrieve normalized live courier tracking for an authorized order.
     *
     * @return array{
     *     order: array{
     *         uuid: string,
     *         order_number: string,
     *         erp_status: string,
     *         erp_status_label: string
     *     },
     *     tracking: array<string, mixed>
     * }
     */
    public function trackOrder(Order $order): array
    {
        $status = $this->resolveOrderStatus($order);

        if ($status === null || ! in_array($status, $this->eligibleOrderStatuses(), true)) {
            throw ValidationException::withMessages([
                'order' => ['Tracking is only available for dispatched orders.'],
            ]);
        }

        $order->loadMissing(['shipment.courier', 'shipment.service']);
        $shipment = $order->shipment;

        if (! $shipment instanceof Shipment || trim((string) $shipment->tracking_number) === '') {
            throw ValidationException::withMessages([
                'tracking_number' => ['This order does not have a valid tracking number.'],
            ]);
        }

        $courier = $shipment->courier;

        if (! $courier instanceof Courier || ! $this->adapterResolver->supports($courier)) {
            throw ValidationException::withMessages([
                'courier' => ['Live tracking is not supported for this order\'s courier.'],
            ]);
        }

        $adapter = $this->adapterResolver->resolve($courier);
        $result = $adapter->track($shipment, $courier);

        return [
            'order' => [
                'uuid' => (string) $order->uuid,
                'order_number' => (string) $order->order_number,
                'erp_status' => $status->value,
                'erp_status_label' => $status->label(),
            ],
            'tracking' => $result->toArray(),
        ];
    }

    private function resolveOrderStatus(Order $order): ?OrderStatus
    {
        return $order->status instanceof OrderStatus
            ? $order->status
            : OrderStatus::tryFrom((string) $order->status);
    }
}
