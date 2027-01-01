<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\IntegrationGrantStatus;
use Feeder\Core\Enums\IntegrationProvider;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\IntegrationGrant;
use Feeder\Core\Models\IntegrationOrderSubmission;
use Feeder\Core\Models\IntegrationOutboxEvent;
use Feeder\Core\Models\Order;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class IntegrationOutboxRecorder
{
    public function recordStatusChange(Order $order, ?OrderStatus $fromStatus, OrderStatus $toStatus): void
    {
        if (! Schema::hasTable('integration_outbox_events')) {
            return;
        }

        $grants = IntegrationGrant::query()
            ->where('company_id', $order->reseller_company_id)
            ->where('provider', IntegrationProvider::BIZBOT->value)
            ->where('status', IntegrationGrantStatus::ACTIVE->value)
            ->get();

        if ($grants->isEmpty()) {
            return;
        }

        $order->loadMissing(['statusHistories']);
        $submission = IntegrationOrderSubmission::query()
            ->where('order_id', $order->id)
            ->orderByDesc('id')
            ->first();

        foreach ($grants as $grant) {
            $eventUuid = (string) Str::uuid();
            $payload = $this->payload($eventUuid, $grant, $order, $fromStatus, $toStatus, $submission?->external_order_id);

            IntegrationOutboxEvent::query()->create([
                'event_uuid' => $eventUuid,
                'integration_grant_id' => $grant->id,
                'order_id' => $order->id,
                'event_type' => $payload['event_type'],
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'attempts' => 0,
                'next_attempt_at' => now(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(
        string $eventUuid,
        IntegrationGrant $grant,
        Order $order,
        ?OrderStatus $fromStatus,
        OrderStatus $toStatus,
        ?string $externalOrderId,
    ): array {
        $eventType = match ($toStatus) {
            OrderStatus::DELIVERED => 'order.delivered',
            OrderStatus::RETURNED => 'order.returned',
            OrderStatus::CANCELLED => 'order.cancelled',
            default => 'order.status_changed',
        };

        $statusChangedAt = optional($order->updated_at)?->toIso8601String() ?? now()->toIso8601String();
        $occurredAt = $statusChangedAt;
        if ($toStatus === OrderStatus::DELIVERED && $order->delivered_at !== null) {
            $occurredAt = $order->delivered_at->toIso8601String();
        }
        if ($toStatus === OrderStatus::RETURNED && $order->returned_at !== null) {
            $occurredAt = $order->returned_at->toIso8601String();
        }

        $orderReference = null;
        if (is_string($externalOrderId) && preg_match('/^bizbot:\d+:(\d+)$/', $externalOrderId, $matches) === 1) {
            $orderReference = $matches[1];
        }

        return [
            'event_id' => $eventUuid,
            'event_type' => $eventType,
            'grant_uuid' => $grant->uuid,
            'order_uuid' => $order->uuid,
            'order_number' => $order->order_number,
            'external_order_id' => $externalOrderId,
            'order_reference' => $orderReference,
            'from_status' => $fromStatus?->value,
            'to_status' => $toStatus->value,
            'status_changed_at' => $statusChangedAt,
            'occurred_at' => $occurredAt,
            'delivered_at' => optional($order->delivered_at)?->toIso8601String(),
            'returned_at' => optional($order->returned_at)?->toIso8601String(),
            'cancelled_at' => optional($order->cancelled_at)?->toIso8601String(),
            'amount' => number_format((float) $order->customer_payable_amount, 2, '.', ''),
            'currency_code' => (string) $order->currency_code_snapshot,
            'is_final' => $toStatus->isPostDispatchOutcome(),
            'delivery_time_source' => 'status_click',
        ];
    }
}
