<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Models\IntegrationOutboxEvent;
use Feeder\Core\Models\IntegrationWebhookEndpoint;
use Illuminate\Support\Facades\Http;
use Throwable;

class IntegrationWebhookDispatcher
{
    public function __construct(
        private readonly IntegrationWebhookEndpointService $endpoints,
        private readonly IntegrationWebhookSigner $signer,
    ) {}

    public function dispatchDue(int $limit = 50): int
    {
        $events = IntegrationOutboxEvent::query()
            ->whereNull('delivered_at')
            ->where(function ($query): void {
                $query->whereNull('next_attempt_at')
                    ->orWhere('next_attempt_at', '<=', now());
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $delivered = 0;
        foreach ($events as $event) {
            if ($this->dispatchOne($event)) {
                $delivered++;
            }
        }

        return $delivered;
    }

    public function dispatchOne(IntegrationOutboxEvent $event): bool
    {
        $maxAttempts = max(1, (int) config('feeder.integration.webhook_max_attempts', 10));
        if ((int) $event->attempts >= $maxAttempts) {
            return false;
        }

        $endpoint = IntegrationWebhookEndpoint::query()
            ->where('integration_grant_id', $event->integration_grant_id)
            ->where('status', 'active')
            ->first();

        if ($endpoint === null) {
            $this->markFailure($event, 'No active webhook endpoint is configured.');

            return false;
        }

        $grant = $event->grant()->with('client')->first();
        $body = (string) $event->payload;
        $path = parse_url((string) $endpoint->url, PHP_URL_PATH) ?: '/';
        $query = parse_url((string) $endpoint->url, PHP_URL_QUERY);
        $pathWithQuery = $query ? $path.'?'.$query : $path;

        try {
            $secret = $this->endpoints->decryptSecret($endpoint);
            $signed = $this->signer->sign($secret, 'POST', $pathWithQuery, $body);
            $timeout = max(3, (int) config('feeder.integration.webhook_timeout_seconds', 10));

            $response = Http::timeout($timeout)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-Feeder-Client-Id' => (string) ($grant?->client?->uuid ?? ''),
                    'X-Feeder-Timestamp' => $signed['timestamp'],
                    'X-Feeder-Nonce' => $signed['nonce'],
                    'X-Feeder-Signature' => $signed['signature'],
                    'X-Feeder-Grant' => (string) ($grant?->uuid ?? ''),
                ])
                ->withBody($body, 'application/json')
                ->post((string) $endpoint->url);

            if ($response->successful()) {
                $event->forceFill([
                    'attempts' => (int) $event->attempts + 1,
                    'delivered_at' => now(),
                    'last_error' => null,
                ])->save();

                return true;
            }

            $this->markFailure($event, 'Webhook HTTP '.$response->status());
        } catch (Throwable $exception) {
            $this->markFailure($event, substr($exception->getMessage(), 0, 500));
        }

        return false;
    }

    private function markFailure(IntegrationOutboxEvent $event, string $error): void
    {
        $attempts = (int) $event->attempts + 1;
        $delayMinutes = min(60, 2 ** min(6, $attempts));

        $event->forceFill([
            'attempts' => $attempts,
            'next_attempt_at' => now()->addMinutes($delayMinutes),
            'last_error' => substr($error, 0, 500),
        ])->save();
    }
}
