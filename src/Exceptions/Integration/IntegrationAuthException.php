<?php

namespace Feeder\Core\Exceptions\Integration;

use Feeder\Core\Enums\IntegrationErrorCode;
use RuntimeException;

class IntegrationAuthException extends RuntimeException
{
    public function __construct(
        public readonly IntegrationErrorCode $errorCode,
        string $message,
        public readonly int $status = 401,
    ) {
        parent::__construct($message);
    }

    public static function unauthorized(string $message = 'Service credentials are invalid.'): self
    {
        return new self(IntegrationErrorCode::SERVICE_UNAUTHORIZED, $message, 401);
    }

    public static function disabled(string $message = 'The integration client is disabled.'): self
    {
        return new self(IntegrationErrorCode::SERVICE_DISABLED, $message, 403);
    }

    public static function signatureInvalid(): self
    {
        return new self(IntegrationErrorCode::SIGNATURE_INVALID, 'Request signature is invalid.', 401);
    }

    public static function replayDetected(): self
    {
        return new self(IntegrationErrorCode::REPLAY_DETECTED, 'Request nonce was already used.', 401);
    }

    public static function timestampExpired(): self
    {
        return new self(IntegrationErrorCode::TIMESTAMP_EXPIRED, 'Request timestamp is outside the allowed window.', 401);
    }

    public static function grantInvalid(string $message = 'Authorization grant is invalid.'): self
    {
        return new self(IntegrationErrorCode::GRANT_INVALID, $message, 401);
    }

    public static function grantRevoked(): self
    {
        return new self(IntegrationErrorCode::GRANT_REVOKED, 'The authorization grant is no longer active.', 403);
    }

    public static function grantExpired(): self
    {
        return new self(IntegrationErrorCode::GRANT_EXPIRED, 'The authorization grant has expired.', 403);
    }

    public static function environmentMismatch(): self
    {
        return new self(IntegrationErrorCode::ENVIRONMENT_MISMATCH, 'Environment namespace mismatch.', 403);
    }
}
