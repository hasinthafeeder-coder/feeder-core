<?php

namespace Feeder\Core\Services\CourierTicket;

use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\User;

/**
 * Authoritative dispatch eligibility and ownership check for Courier Tickets.
 *
 * Uses existing order lifecycle statuses (DISPATCHED, DELIVERED, RETURNED)
 * and existing shipment/courier_service relationships without inventing
 * any parallel dispatch state.
 */
class CourierTicketEligibilityService
{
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

    public function isOrderDispatchedEligible(Order $order): bool
    {
        $status = $order->status instanceof OrderStatus
            ? $order->status
            : OrderStatus::tryFrom((string) $order->status);

        if ($status === null || ! in_array($status, $this->eligibleOrderStatuses(), true)) {
            return false;
        }

        $order->loadMissing('shipment');
        $shipment = $order->shipment;

        return $shipment instanceof Shipment
            && (int) $shipment->courier_id > 0
            && (int) $shipment->courier_service_id > 0;
    }

    public function canResellerReportIssue(User $reseller, Order $order): bool
    {
        if (! $reseller->isReseller() || (int) $reseller->company_id <= 0) {
            return false;
        }

        if ((int) $order->reseller_company_id !== (int) $reseller->company_id) {
            return false;
        }

        if (! $reseller->hasPermission('courier_tickets.create')) {
            return false;
        }

        return $this->isOrderDispatchedEligible($order);
    }
}
