<?php

namespace Feeder\Core\Support\Integration;

/**
 * Canonical request string for Feeder Integration HMAC-SHA256 signatures.
 *
 * Format (LF-separated, no trailing newline):
 *   {timestamp}\n{nonce}\n{METHOD}\n{path_with_query}\n{sha256_hex(raw_body)}
 *
 * path_with_query is the request path starting with "/" plus raw query string
 * when present (e.g. /api/integration/v1/company or /api/...?a=1).
 */
final class IntegrationCanonicalRequest
{
    public static function build(
        string $timestamp,
        string $nonce,
        string $method,
        string $pathWithQuery,
        string $rawBody,
    ): string {
        $method = strtoupper($method);
        $pathWithQuery = $pathWithQuery === '' ? '/' : $pathWithQuery;
        $bodyHash = hash('sha256', $rawBody);

        return implode("\n", [
            $timestamp,
            $nonce,
            $method,
            $pathWithQuery,
            $bodyHash,
        ]);
    }

    public static function sign(string $secret, string $canonical): string
    {
        return hash_hmac('sha256', $canonical, $secret);
    }

    public static function signaturesMatch(string $expected, string $provided): bool
    {
        if ($expected === '' || $provided === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }
}
