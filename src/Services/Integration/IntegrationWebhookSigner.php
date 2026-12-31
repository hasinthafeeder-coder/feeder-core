<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Support\Integration\IntegrationCanonicalRequest;

class IntegrationWebhookSigner
{
    /**
     * @return array{timestamp: string, nonce: string, signature: string, canonical: string}
     */
    public function sign(string $secret, string $method, string $pathWithQuery, string $rawBody, ?string $nonce = null, ?int $timestamp = null): array
    {
        $timestamp = (string) ($timestamp ?? time());
        $nonce = $nonce ?? bin2hex(random_bytes(16));
        $canonical = IntegrationCanonicalRequest::build($timestamp, $nonce, $method, $pathWithQuery, $rawBody);

        return [
            'timestamp' => $timestamp,
            'nonce' => $nonce,
            'signature' => IntegrationCanonicalRequest::sign($secret, $canonical),
            'canonical' => $canonical,
        ];
    }

    public function verify(string $secret, string $method, string $pathWithQuery, string $rawBody, string $timestamp, string $nonce, string $signature): bool
    {
        $canonical = IntegrationCanonicalRequest::build($timestamp, $nonce, $method, $pathWithQuery, $rawBody);
        $expected = IntegrationCanonicalRequest::sign($secret, $canonical);

        return IntegrationCanonicalRequest::signaturesMatch($expected, $signature);
    }
}
