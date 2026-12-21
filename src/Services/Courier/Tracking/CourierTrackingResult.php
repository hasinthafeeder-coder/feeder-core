<?php

namespace Feeder\Core\Services\Courier\Tracking;

final class CourierTrackingResult
{
    /**
     * @param  list<CourierTrackingEvent>  $events
     * @param  array<string, mixed>  $carrierOrder
     */
    public function __construct(
        public readonly string $trackingNumber,
        public readonly string $courierCode,
        public readonly string $courierName,
        public readonly ?string $serviceName,
        public readonly string $currentStatus,
        public readonly ?string $currentStatusColor,
        public readonly bool $hasEvents,
        public readonly bool $supportsHistory,
        public readonly ?string $lastUpdatedAt,
        public readonly ?string $lastUpdatedAtFormatted,
        public readonly ?string $lastUpdatedAgo,
        public readonly ?string $estimatedDeliveryDate,
        public readonly ?CourierTrackingEvent $latestEvent,
        public readonly array $events,
        public readonly array $carrierOrder = [],
    ) {
    }

    /**
     * @return array{
     *     tracking_number: string,
     *     courier_code: string,
     *     courier_name: string,
     *     service_name: ?string,
     *     current_status: string,
     *     current_status_color: ?string,
     *     has_events: bool,
     *     supports_history: bool,
     *     last_updated_at: ?string,
     *     last_updated_at_formatted: ?string,
     *     last_updated_ago: ?string,
     *     estimated_delivery_date: ?string,
     *     latest_event: ?array<string, mixed>,
     *     events: list<array<string, mixed>>,
     *     carrier_order: array<string, mixed>
     * }
     */
    public function toArray(): array
    {
        return [
            'tracking_number' => $this->trackingNumber,
            'courier_code' => $this->courierCode,
            'courier_name' => $this->courierName,
            'service_name' => $this->serviceName,
            'current_status' => $this->currentStatus,
            'current_status_color' => $this->currentStatusColor,
            'has_events' => $this->hasEvents,
            'supports_history' => $this->supportsHistory,
            'last_updated_at' => $this->lastUpdatedAt,
            'last_updated_at_formatted' => $this->lastUpdatedAtFormatted,
            'last_updated_ago' => $this->lastUpdatedAgo,
            'estimated_delivery_date' => $this->estimatedDeliveryDate,
            'latest_event' => $this->latestEvent?->toArray(),
            'events' => array_map(
                static fn (CourierTrackingEvent $event): array => $event->toArray(),
                $this->events,
            ),
            'carrier_order' => $this->carrierOrder,
        ];
    }
}
