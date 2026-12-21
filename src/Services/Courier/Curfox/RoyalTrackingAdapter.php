<?php

namespace Feeder\Core\Services\Courier\Curfox;

use Carbon\CarbonImmutable;
use Feeder\Core\Contracts\Courier\CourierTrackingAdapter;
use Feeder\Core\Exceptions\CourierTrackingException;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Services\Courier\Tracking\CourierTrackingEvent;
use Feeder\Core\Services\Courier\Tracking\CourierTrackingResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Royal Express / Curfox live order tracking adapter.
 *
 * Uses Curfox's public tracking endpoint with the configured X-tenant header.
 * Never logs credentials, authorization headers, or raw provider payloads.
 */
final class RoyalTrackingAdapter implements CourierTrackingAdapter
{
    private const TRACKING_PATH = '/api/public/order/tracking-info';

    private const DEFAULT_CONNECT_TIMEOUT_SECONDS = 5;

    private const DEFAULT_TIMEOUT_SECONDS = 15;

    public function __construct(
        private readonly CurfoxConfig $config,
    ) {
    }

    public function track(Shipment $shipment, Courier $courier): CourierTrackingResult
    {
        $trackingNumber = trim((string) $shipment->tracking_number);
        $courierName = trim((string) $courier->name) !== '' ? (string) $courier->name : 'Royal Express';
        $courierCode = strtoupper(trim((string) $courier->code)) ?: 'ROYAL';

        try {
            $connection = $this->config->connection();
        } catch (RuntimeException $e) {
            Log::warning('courier_tracking_configuration_error', [
                'courier_code' => $courierCode,
                'category' => CourierTrackingException::CATEGORY_CONFIGURATION,
            ]);

            throw CourierTrackingException::configuration($courierName, $e);
        }

        $connectTimeout = max(
            1,
            (int) config('feeder.courier_tracking.connect_timeout_seconds', self::DEFAULT_CONNECT_TIMEOUT_SECONDS)
        );
        $timeout = max(
            $connectTimeout,
            (int) config('feeder.courier_tracking.timeout_seconds', self::DEFAULT_TIMEOUT_SECONDS)
        );

        try {
            $response = Http::baseUrl($connection['base_url'])
                ->asJson()
                ->withHeaders([
                    'Accept' => 'application/json, text/plain, */*',
                    'X-tenant' => $connection['tenant'],
                ])
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->post(self::TRACKING_PATH, [
                    'waybill_number' => $trackingNumber,
                ]);
        } catch (ConnectionException $e) {
            $isTimeout = $this->isTimeoutMessage($e->getMessage());

            Log::warning('courier_tracking_connection_failed', [
                'courier_code' => $courierCode,
                'category' => $isTimeout
                    ? CourierTrackingException::CATEGORY_TIMEOUT
                    : CourierTrackingException::CATEGORY_UNAVAILABLE,
            ]);

            if ($isTimeout) {
                throw CourierTrackingException::timeout($courierName, $e);
            }

            throw CourierTrackingException::temporarilyUnavailable($courierName, $e);
        } catch (Throwable $e) {
            Log::warning('courier_tracking_request_failed', [
                'courier_code' => $courierCode,
                'category' => CourierTrackingException::CATEGORY_UNAVAILABLE,
            ]);

            throw CourierTrackingException::temporarilyUnavailable($courierName, $e);
        }

        $payload = $this->decodeResponse($response, $courierCode, $courierName);

        return $this->normalize($payload, $shipment, $courier, $trackingNumber, $courierCode, $courierName);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeResponse(Response $response, string $courierCode, string $courierName): array
    {
        $status = $response->status();

        if ($status === 401 || $status === 403) {
            Log::warning('courier_tracking_http_failed', [
                'courier_code' => $courierCode,
                'http_status' => $status,
                'category' => CourierTrackingException::CATEGORY_AUTHENTICATION,
            ]);

            throw CourierTrackingException::authentication($courierName);
        }

        if ($status === 404) {
            Log::info('courier_tracking_not_found', [
                'courier_code' => $courierCode,
                'http_status' => $status,
                'category' => CourierTrackingException::CATEGORY_NOT_FOUND,
            ]);

            throw CourierTrackingException::notFound($courierName);
        }

        if ($response->failed()) {
            Log::warning('courier_tracking_http_failed', [
                'courier_code' => $courierCode,
                'http_status' => $status,
                'category' => CourierTrackingException::CATEGORY_UNAVAILABLE,
            ]);

            throw CourierTrackingException::temporarilyUnavailable($courierName);
        }

        $json = $response->json();

        if (! is_array($json) || ! array_key_exists('data', $json) || ! is_array($json['data'])) {
            Log::warning('courier_tracking_invalid_payload', [
                'courier_code' => $courierCode,
                'http_status' => $status,
                'category' => CourierTrackingException::CATEGORY_INVALID_RESPONSE,
            ]);

            throw CourierTrackingException::invalidResponse($courierName);
        }

        return $json['data'];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalize(
        array $data,
        Shipment $shipment,
        Courier $courier,
        string $trackingNumber,
        string $courierCode,
        string $courierName,
    ): CourierTrackingResult {
        $shipment->loadMissing('service');

        $rawTimeline = is_array($data['timeline'] ?? null) ? $data['timeline'] : [];
        $indexedEvents = [];

        foreach (array_values($rawTimeline) as $index => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $parsed = $this->normalizeEvent($entry);
            $indexedEvents[] = [
                'index' => $index,
                'timestamp' => $parsed['timestamp'],
                'event' => $parsed['event'],
            ];
        }

        // Order newest first when carrier timestamps are available; keep relative order otherwise.
        usort($indexedEvents, static function (array $left, array $right): int {
            $leftTs = $left['timestamp'];
            $rightTs = $right['timestamp'];

            if ($leftTs !== null && $rightTs !== null && $leftTs !== $rightTs) {
                return $rightTs <=> $leftTs;
            }

            if ($leftTs !== null && $rightTs === null) {
                return -1;
            }

            if ($leftTs === null && $rightTs !== null) {
                return 1;
            }

            return $left['index'] <=> $right['index'];
        });

        /** @var list<CourierTrackingEvent> $events */
        $events = array_map(
            static fn (array $row): CourierTrackingEvent => $row['event'],
            $indexedEvents,
        );

        $latestEvent = $events[0] ?? null;
        $hasEvents = $events !== [];

        $rawOrder = is_array($data['order'] ?? null) ? $data['order'] : [];
        $carrierOrder = $this->extractCarrierOrder($rawOrder);
        $estimatedDelivery = $this->extractEstimatedDelivery($rawOrder, $data);

        $resolvedTrackingNumber = $this->trimmedString($rawOrder['waybill_number'] ?? null)
            ?? $trackingNumber;

        return new CourierTrackingResult(
            trackingNumber: $resolvedTrackingNumber,
            courierCode: $courierCode,
            courierName: $courierName,
            serviceName: $shipment->service?->name !== null ? (string) $shipment->service->name : null,
            currentStatus: $latestEvent?->status ?? 'No tracking updates yet',
            currentStatusColor: $latestEvent?->statusColor,
            hasEvents: $hasEvents,
            supportsHistory: true,
            lastUpdatedAt: $latestEvent?->occurredAt,
            lastUpdatedAtFormatted: $latestEvent?->occurredAtFormatted,
            lastUpdatedAgo: $latestEvent?->relativeTime,
            estimatedDeliveryDate: $estimatedDelivery,
            latestEvent: $latestEvent,
            events: $events,
            carrierOrder: $carrierOrder,
        );
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{timestamp: ?int, event: CourierTrackingEvent}
     */
    private function normalizeEvent(array $entry): array
    {
        $statusField = $entry['status'] ?? null;
        $statusName = null;
        $statusColor = null;

        if (is_array($statusField)) {
            $statusName = $this->trimmedString($statusField['name'] ?? null);
            $statusColor = $this->sanitizeHexColor($statusField['color'] ?? null);
        } elseif (is_string($statusField)) {
            $statusName = $this->trimmedString($statusField);
        }

        $parsedDate = $this->parseDate($entry['date_time'] ?? null);
        $occurredAt = $parsedDate?->toIso8601String();
        $occurredAtFormatted = $parsedDate
            ? $parsedDate->setTimezone((string) config('app.timezone', 'UTC'))->format('d M Y, h:i A')
            : null;

        $relativeTime = $this->trimmedString($entry['date_time_ago'] ?? null);
        $location = $this->extractLocation($entry);
        $remarks = $this->extractRemarks($entry);
        $actor = $this->extractActor($entry['user'] ?? null);

        return [
            'timestamp' => $parsedDate?->getTimestamp(),
            'event' => new CourierTrackingEvent(
                status: $statusName ?? 'Unknown',
                statusColor: $statusColor,
                occurredAt: $occurredAt,
                occurredAtFormatted: $occurredAtFormatted,
                relativeTime: $relativeTime,
                location: $location,
                remarks: $remarks,
                actor: $actor,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function extractLocation(array $entry): ?string
    {
        foreach (['location', 'branch', 'hub', 'city', 'destination'] as $key) {
            $value = $entry[$key] ?? null;

            if (is_array($value)) {
                $candidate = $this->trimmedString($value['name'] ?? null);
            } else {
                $candidate = $this->trimmedString($value);
            }

            if ($candidate !== null && $candidate !== '-') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function extractRemarks(array $entry): ?string
    {
        foreach (['remarks', 'remark', 'comment', 'description', 'note', 'reason'] as $key) {
            $candidate = $this->trimmedString($entry[$key] ?? null);

            if ($candidate !== null && $candidate !== '-') {
                return $candidate;
            }
        }

        return null;
    }

    private function extractActor(mixed $user): ?string
    {
        if (! is_array($user)) {
            return null;
        }

        $parts = [];

        foreach (['first_name', 'last_name'] as $key) {
            $part = $this->trimmedString($user[$key] ?? null);

            if ($part !== null && $part !== '-' && $part !== '--') {
                $parts[] = $part;
            }
        }

        if ($parts === []) {
            return null;
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array<string, mixed>  $rawOrder
     * @return array<string, mixed>
     */
    private function extractCarrierOrder(array $rawOrder): array
    {
        $summary = [];

        $waybill = $this->trimmedString($rawOrder['waybill_number'] ?? null);
        if ($waybill !== null) {
            $summary['waybill_number'] = $waybill;
        }

        if (isset($rawOrder['weight']) && is_numeric($rawOrder['weight'])) {
            $summary['weight'] = (float) $rawOrder['weight'];
        }

        if (isset($rawOrder['cod']) && is_numeric($rawOrder['cod'])) {
            $summary['cod'] = (float) $rawOrder['cod'];
        }

        $merchant = $this->trimmedString($rawOrder['merchant'] ?? null);
        if ($merchant !== null) {
            $summary['merchant'] = $merchant;
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $rawOrder
     * @param  array<string, mixed>  $data
     */
    private function extractEstimatedDelivery(array $rawOrder, array $data): ?string
    {
        foreach (['estimated_delivery_date', 'estimated_delivery', 'eta'] as $key) {
            $candidate = $this->trimmedString($rawOrder[$key] ?? $data[$key] ?? null);

            if ($candidate === null) {
                continue;
            }

            $parsed = $this->parseDate($candidate);

            return $parsed !== null
                ? $parsed->setTimezone((string) config('app.timezone', 'UTC'))->format('d M Y')
                : $candidate;
        }

        return null;
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        $raw = $this->trimmedString($value);

        if ($raw === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw);
        } catch (Throwable) {
            return null;
        }
    }

    private function sanitizeHexColor(mixed $value): ?string
    {
        $color = $this->trimmedString($value);

        if ($color === null) {
            return null;
        }

        return preg_match('/^#[0-9A-Fa-f]{3,8}$/', $color) === 1 ? $color : null;
    }

    private function trimmedString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function isTimeoutMessage(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'timed out')
            || str_contains($lower, 'timeout')
            || str_contains($lower, 'curl error 28');
    }
}
