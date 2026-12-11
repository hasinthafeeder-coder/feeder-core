<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\IntegrationClientStatus;
use Feeder\Core\Exceptions\Integration\IntegrationAuthException;
use Feeder\Core\Models\IntegrationClient;
use Feeder\Core\Support\Integration\IntegrationCanonicalRequest;
use Feeder\Core\Support\Integration\IntegrationSecretHasher;
use Illuminate\Http\Request;

class IntegrationServiceAuthenticator
{
    public function __construct(
        private readonly IntegrationNonceService $nonceService,
    ) {
    }

    /**
     * Authenticate Sellora platform service identity + HMAC replay controls.
     *
     * Required headers:
     * - X-Feeder-Client-Id
     * - X-Feeder-Timestamp (unix seconds)
     * - X-Feeder-Nonce
     * - X-Feeder-Signature (hex HMAC-SHA256)
     * - Authorization: Bearer <client_secret>
     *
     * The raw secret is required over TLS so Argon2id hashes can be verified
     * at rest while HMAC integrity/replay uses the same presented secret.
     *
     * @return array{client: IntegrationClient, secret: string}
     */
    public function authenticate(Request $request): array
    {
        $clientId = trim((string) $request->header('X-Feeder-Client-Id', ''));
        $timestamp = trim((string) $request->header('X-Feeder-Timestamp', ''));
        $nonce = trim((string) $request->header('X-Feeder-Nonce', ''));
        $signature = trim((string) $request->header('X-Feeder-Signature', ''));
        $secret = $this->extractBearerSecret($request);

        if ($clientId === '' || $timestamp === '' || $nonce === '' || $signature === '' || $secret === '') {
            throw IntegrationAuthException::unauthorized();
        }

        if (! ctype_digit($timestamp)) {
            throw IntegrationAuthException::timestampExpired();
        }

        $skew = (int) config('feeder.integration.clock_skew_seconds', 300);
        $now = time();
        $ts = (int) $timestamp;

        if (abs($now - $ts) > max(30, $skew)) {
            throw IntegrationAuthException::timestampExpired();
        }

        /** @var IntegrationClient|null $client */
        $client = IntegrationClient::query()->where('uuid', $clientId)->first();

        if ($client === null) {
            throw IntegrationAuthException::unauthorized();
        }

        $status = $client->status instanceof IntegrationClientStatus
            ? $client->status
            : IntegrationClientStatus::tryFrom((string) $client->status);

        if ($status === IntegrationClientStatus::DISABLED) {
            throw IntegrationAuthException::disabled();
        }

        if ($status !== IntegrationClientStatus::ACTIVE) {
            throw IntegrationAuthException::unauthorized();
        }

        $expectedNamespace = (string) config('feeder.integration.environment_namespace', '');
        if ($expectedNamespace !== '' && $client->environment_namespace !== $expectedNamespace) {
            throw IntegrationAuthException::environmentMismatch();
        }

        if (! $this->secretMatches($client, $secret)) {
            throw IntegrationAuthException::unauthorized();
        }

        if ($client->allowed_ips !== null && $client->allowed_ips !== []) {
            $ip = (string) $request->ip();
            if (! in_array($ip, $client->allowed_ips, true)) {
                throw IntegrationAuthException::unauthorized('Client IP is not allowed.');
            }
        }

        $pathWithQuery = '/'.ltrim($request->getRequestUri(), '/');
        // getRequestUri includes query; ensure leading slash only once
        if (str_starts_with($request->getRequestUri(), '/')) {
            $pathWithQuery = $request->getRequestUri();
        }

        $canonical = IntegrationCanonicalRequest::build(
            $timestamp,
            $nonce,
            $request->getMethod(),
            $pathWithQuery,
            (string) $request->getContent(),
        );

        $expectedSignature = IntegrationCanonicalRequest::sign($secret, $canonical);

        if (! IntegrationCanonicalRequest::signaturesMatch($expectedSignature, $signature)) {
            throw IntegrationAuthException::signatureInvalid();
        }

        $nonceTtl = (int) config('feeder.integration.nonce_ttl_seconds', 600);
        $this->nonceService->consume($client, $nonce, $nonceTtl);

        return [
            'client' => $client,
            'secret' => $secret,
        ];
    }

    private function extractBearerSecret(Request $request): string
    {
        $authorization = (string) $request->header('Authorization', '');

        if (! str_starts_with($authorization, 'Bearer ')) {
            return '';
        }

        return trim(substr($authorization, 7));
    }

    private function secretMatches(IntegrationClient $client, string $secret): bool
    {
        if (IntegrationSecretHasher::verifySecret($secret, (string) $client->secret_hash)) {
            return true;
        }

        if ($client->secret_hash_previous === null || $client->previous_secret_expires_at === null) {
            return false;
        }

        if ($client->previous_secret_expires_at->isPast()) {
            return false;
        }

        return IntegrationSecretHasher::verifySecret($secret, (string) $client->secret_hash_previous);
    }
}
