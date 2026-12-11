<?php

namespace Feeder\Core\Services\Sms;

final class SmsDispatchResult
{
    public function __construct(
        public readonly bool $accepted,
        public readonly ?string $providerStatus = null,
        public readonly ?string $providerStatusCode = null,
        public readonly ?string $safeFailureReason = null,
    ) {}

    public static function accepted(?string $providerStatus = null, ?string $providerStatusCode = null): self
    {
        return new self(
            accepted: true,
            providerStatus: $providerStatus,
            providerStatusCode: $providerStatusCode,
        );
    }

    public static function rejected(string $safeFailureReason, ?string $providerStatus = null, ?string $providerStatusCode = null): self
    {
        return new self(
            accepted: false,
            providerStatus: $providerStatus,
            providerStatusCode: $providerStatusCode,
            safeFailureReason: $safeFailureReason,
        );
    }
}
