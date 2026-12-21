<?php

namespace Feeder\Core\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Safe, sanitized exception for live courier tracking failures.
 *
 * Messages are safe to display to authenticated portal users and must never
 * expose provider credentials, authorization headers, or raw provider bodies.
 */
final class CourierTrackingException extends RuntimeException
{
    public const CATEGORY_TIMEOUT = 'timeout';

    public const CATEGORY_AUTHENTICATION = 'authentication';

    public const CATEGORY_UNAVAILABLE = 'unavailable';

    public const CATEGORY_NOT_FOUND = 'not_found';

    public const CATEGORY_INVALID_RESPONSE = 'invalid_response';

    public const CATEGORY_CONFIGURATION = 'configuration';

    public function __construct(
        public readonly string $category,
        string $message,
        public readonly bool $retryable = false,
        public readonly int $httpStatus = 503,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function timeout(string $courierName, ?Throwable $previous = null): self
    {
        return new self(
            category: self::CATEGORY_TIMEOUT,
            message: sprintf('%s tracking timed out. Please try again shortly.', $courierName),
            retryable: true,
            httpStatus: 504,
            previous: $previous,
        );
    }

    public static function authentication(string $courierName, ?Throwable $previous = null): self
    {
        return new self(
            category: self::CATEGORY_AUTHENTICATION,
            message: sprintf('%s tracking is temporarily unavailable due to a courier authentication issue.', $courierName),
            retryable: false,
            httpStatus: 503,
            previous: $previous,
        );
    }

    public static function temporarilyUnavailable(string $courierName, ?Throwable $previous = null): self
    {
        return new self(
            category: self::CATEGORY_UNAVAILABLE,
            message: sprintf('%s tracking is temporarily unavailable. Please try again shortly.', $courierName),
            retryable: true,
            httpStatus: 503,
            previous: $previous,
        );
    }

    public static function notFound(string $courierName): self
    {
        return new self(
            category: self::CATEGORY_NOT_FOUND,
            message: sprintf('No tracking record was found with %s for this waybill yet.', $courierName),
            retryable: true,
            httpStatus: 404,
        );
    }

    public static function invalidResponse(string $courierName, ?Throwable $previous = null): self
    {
        return new self(
            category: self::CATEGORY_INVALID_RESPONSE,
            message: sprintf('%s returned an unexpected tracking response. Please try again shortly.', $courierName),
            retryable: true,
            httpStatus: 502,
            previous: $previous,
        );
    }

    public static function configuration(string $courierName, ?Throwable $previous = null): self
    {
        return new self(
            category: self::CATEGORY_CONFIGURATION,
            message: sprintf('%s tracking configuration is incomplete. Please contact support.', $courierName),
            retryable: false,
            httpStatus: 503,
            previous: $previous,
        );
    }
}
