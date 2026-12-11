<?php

namespace Feeder\Core\Services\Sms\Ipromo;

use Feeder\Core\Contracts\Sms\SmsGatewayInterface;
use Feeder\Core\Exceptions\SmsGatewayException;
use Feeder\Core\Services\Sms\SmsDispatchResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class IpromoSmsGateway implements SmsGatewayInterface
{
    public function send(string $countryCode, string $nationalNumber, string $message): SmsDispatchResult
    {
        $username = trim((string) config('feeder.sms.ipromo.username'));
        $apiKey = trim((string) config('feeder.sms.ipromo.api_key'));
        $endpoint = trim((string) config('feeder.sms.ipromo.endpoint'));

        if ($username === '' || $apiKey === '' || $endpoint === '') {
            throw SmsGatewayException::configuration();
        }

        $senderId = (string) config('feeder.sms.ipromo.sender_id', 'E');

        $payload = [
            'username' => $username,
            'api_key' => $apiKey,
            'sender_id' => $senderId,
            'country_code' => $countryCode,
            'numbers' => $nationalNumber,
            'message' => $message,
            'msg_class' => (string) config('feeder.sms.ipromo.message_class', '1'),
            'content_type' => (string) config('feeder.sms.ipromo.content_type', 'T'),
            'delivery_report' => (string) config('feeder.sms.ipromo.delivery_report', '0'),
        ];

        $timeout = max(5, (int) config('feeder.sms.ipromo.timeout_seconds', 15));
        $context = $this->safeRequestContext($endpoint, $countryCode, $nationalNumber, $senderId);

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->post($endpoint, $payload);
        } catch (ConnectionException $e) {
            $this->logDispatch('warning', 'connection', $context, [
                'transport_error' => $e->getMessage(),
            ]);

            throw SmsGatewayException::unavailable();
        } catch (Throwable $e) {
            $this->logDispatch('warning', 'unexpected', $context, [
                'transport_error' => $e::class,
            ]);

            throw SmsGatewayException::unavailable();
        }

        $body = $response->json();
        $providerMeta = $this->extractProviderMeta(is_array($body) ? $body : []);

        if ($response->failed()) {
            $this->logDispatch('warning', 'http', $context, array_merge($providerMeta, [
                'http_status' => $response->status(),
            ]));

            throw SmsGatewayException::unavailable();
        }

        if (! is_array($body)) {
            $this->logDispatch('warning', 'invalid_json', $context, [
                'http_status' => $response->status(),
                'body_preview' => $this->safeBodyPreview($response),
            ]);

            throw SmsGatewayException::unavailable();
        }

        $status = isset($body['status']) ? strtoupper(trim((string) $body['status'])) : null;
        $statusCode = isset($body['status_code']) ? trim((string) $body['status_code']) : null;

        if ($status === 'SENDING' && $statusCode === '100') {
            $this->logDispatch('info', 'accepted', $context, array_merge($providerMeta, [
                'http_status' => $response->status(),
                'note' => 'Provider accepted for processing; this is not proof of handset delivery.',
            ]));

            return SmsDispatchResult::accepted($status, $statusCode);
        }

        $this->logDispatch('warning', 'rejected', $context, array_merge($providerMeta, [
            'http_status' => $response->status(),
        ]));

        return SmsDispatchResult::rejected(
            'Verification SMS could not be sent. Please check the number and try again.',
            $status,
            $statusCode,
        );
    }

    /**
     * @return array{
     *     endpoint: string,
     *     country_code: string,
     *     numbers_masked: string,
     *     sender_id: string
     * }
     */
    private function safeRequestContext(
        string $endpoint,
        string $countryCode,
        string $nationalNumber,
        string $senderId,
    ): array {
        return [
            'endpoint' => $endpoint,
            'country_code' => $countryCode,
            'numbers_masked' => $this->maskNumber($nationalNumber),
            'sender_id' => $senderId,
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{
     *     provider_status: string|null,
     *     provider_status_code: string|null,
     *     provider_reference: string|null,
     *     provider_description: string|null
     * }
     */
    private function extractProviderMeta(array $body): array
    {
        $reference = $body['campaign_id']
            ?? $body['reference']
            ?? $body['ref']
            ?? $body['message_id']
            ?? null;

        $description = $body['description']
            ?? $body['message']
            ?? $body['status_description']
            ?? null;

        return [
            'provider_status' => isset($body['status']) ? strtoupper(trim((string) $body['status'])) : null,
            'provider_status_code' => isset($body['status_code']) ? trim((string) $body['status_code']) : null,
            'provider_reference' => $reference !== null ? trim((string) $reference) : null,
            'provider_description' => is_string($description) ? trim($description) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function logDispatch(string $level, string $failureType, array $context, array $extra = []): void
    {
        Log::log($level, 'iPromo SMS dispatch.', array_merge($context, $extra, [
            'failure_type' => $failureType,
        ]));
    }

    private function maskNumber(string $nationalNumber): string
    {
        $digits = preg_replace('/\D+/', '', $nationalNumber) ?? '';

        if (strlen($digits) < 4) {
            return '***';
        }

        return str_repeat('*', max(0, strlen($digits) - 4)).substr($digits, -4);
    }

    private function safeBodyPreview(Response $response): string
    {
        $raw = preg_replace('/\s+/', ' ', $response->body()) ?? '';

        return substr($raw, 0, 180);
    }
}
