<?php

namespace Feeder\Core\Services\Courier\TransExpress;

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
 * TransExpress live order tracking adapter.
 *
 * Uses TransExpress's tracking endpoint with the shipment's authoritative tracking number.
 * Never logs credentials, authorization headers, customer PII, or raw provider payloads.
 */
final class TransExpressTrackingAdapter implements CourierTrackingAdapter
{
    private const TRACKING_PATH = '/api/tracking';

    private const DEFAULT_CONNECT_TIMEOUT_SECONDS = 5;

    private const DEFAULT_TIMEOUT_SECONDS = 15;

    public function __construct(
        private readonly TransExpressConfig $config,
    ) {
    }

    public function track(Shipment $shipment, Courier $courier): CourierTrackingResult
    {
        $trackingNumber = trim((string) $shipment->tracking_number);
        $courierName = trim((string) $courier->name) !== '' ? (string) $courier->name : 'TransExpress';
        $courierCode = strtoupper(trim((string) $courier->code)) ?: 'TRANSEXPRESS';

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
                ->acceptJson()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->post(self::TRACKING_PATH, [
                    'waybill_id' => $trackingNumber,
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

        return $this->normalize($payload, $shipment, $trackingNumber, $courierCode, $courierName);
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

        $json = $response->json();

        if ($status === 404 || $this->isInvalidWaybillPayload($json)) {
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

    private function isInvalidWaybillPayload(mixed $json): bool
    {
        if (! is_array($json) || ! isset($json['errors']) || ! is_array($json['errors'])) {
            return false;
        }

        $waybillErrors = $json['errors']['waybill_id'] ?? null;

        if (is_array($waybillErrors) && $waybillErrors !== []) {
            return true;
        }

        return is_string($waybillErrors) && trim($waybillErrors) !== '';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalize(
        array $data,
        Shipment $shipment,
        string $trackingNumber,
        string $courierCode,
        string $courierName,
    ): CourierTrackingResult {
        $shipment->loadMissing('service');

        $rawHistory = is_array($data['status_history'] ?? null) ? $data['status_history'] : [];
        $indexedEvents = [];

        foreach (array_values($rawHistory) as $index => $entry) {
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

        $currentStatus = $this->trimmedString($data['current_status'] ?? null)
            ?? $latestEvent?->status
            ?? 'No tracking updates yet';

        $resolvedTrackingNumber = $this->trimmedString($data['waybill_id'] ?? null)
            ?? $trackingNumber;

        return new CourierTrackingResult(
            trackingNumber: $resolvedTrackingNumber,
            courierCode: $courierCode,
            courierName: $courierName,
            serviceName: $shipment->service?->name !== null ? (string) $shipment->service->name : null,
            currentStatus: $currentStatus,
            currentStatusColor: null,
            hasEvents: $hasEvents,
            supportsHistory: true,
            lastUpdatedAt: $latestEvent?->occurredAt,
            lastUpdatedAtFormatted: $latestEvent?->occurredAtFormatted,
            lastUpdatedAgo: null,
            estimatedDeliveryDate: null,
            latestEvent: $latestEvent,
            events: $events,
            carrierOrder: $this->extractCarrierOrder($data),
        );
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{timestamp: ?int, event: CourierTrackingEvent}
     */
    private function normalizeEvent(array $entry): array
    {
        $statusName = $this->trimmedString($entry['name'] ?? null);
        $parsedDate = $this->parseDate($entry['added_date'] ?? null);
        $occurredAt = $parsedDate?->toIso8601String();
        $occurredAtFormatted = $parsedDate
            ? $parsedDate->setTimezone((string) config('app.timezone', 'UTC'))->format('d M Y, h:i A')
            : null;

        $remarks = $this->trimmedString($entry['remarks'] ?? null);
        if ($remarks === '-') {
            $remarks = null;
        }

        return [
            'timestamp' => $parsedDate?->getTimestamp(),
            'event' => new CourierTrackingEvent(
                status: $statusName ?? 'Unknown',
                statusColor: null,
                occurredAt: $occurredAt,
                occurredAtFormatted: $occurredAtFormatted,
                relativeTime: null,
                location: null,
                remarks: $remarks,
                actor: null,
            ),
        ];
    }

    /**
     * Extract only non-PII carrier shipment metadata.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function extractCarrierOrder(array $data): array
    {
        $summary = [];

        $waybill = $this->trimmedString($data['waybill_id'] ?? null);
        if ($waybill !== null) {
            $summary['waybill_number'] = $waybill;
        }

        if (isset($data['weight']) && is_numeric($data['weight'])) {
            $summary['weight'] = (float) $data['weight'];
        }

        return $summary;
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
