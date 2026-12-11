<?php

namespace Feeder\Core\Exceptions;

use RuntimeException;

/**
 * SMS provider failure with a user-safe message.
 * Provider payloads and credentials must never be attached for end-user display.
 */
class SmsGatewayException extends RuntimeException
{
    public static function configuration(): self
    {
        return new self('SMS service is not configured. Please try again later.');
    }

    public static function unavailable(): self
    {
        return new self('Unable to send verification SMS right now. Please try again shortly.');
    }

    public static function rejected(): self
    {
        return new self('Verification SMS could not be sent. Please check the number and try again.');
    }
}
