<?php

namespace Feeder\Core\Exceptions\Integration;

use Feeder\Core\Enums\IntegrationErrorCode;
use RuntimeException;

class IntegrationOrderException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly IntegrationErrorCode $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function validation(string $message, array $details = []): self
    {
        return new self(IntegrationErrorCode::VALIDATION_FAILED, $message, 422, $details);
    }

    public static function notFound(string $message = 'The requested resource was not found.'): self
    {
        return new self(IntegrationErrorCode::NOT_FOUND, $message, 404);
    }

    public static function idempotencyConflict(): self
    {
        return new self(
            IntegrationErrorCode::IDEMPOTENCY_CONFLICT,
            'This idempotency key was already used with a different request body.',
            409,
        );
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function stockUnavailable(array $details = []): self
    {
        return new self(
            IntegrationErrorCode::STOCK_UNAVAILABLE,
            'Insufficient stock to reserve this order.',
            409,
            $details,
        );
    }
}
