<?php

namespace Feeder\Core\Services\Courier;

use Feeder\Core\Contracts\Courier\CourierTrackingAdapter;
use Feeder\Core\Models\Courier;
use Illuminate\Contracts\Container\Container;
use Illuminate\Validation\ValidationException;

/**
 * Resolves the CourierTrackingAdapter for an authoritative courier code.
 *
 * Adapters are registered via config('feeder.courier_tracking_adapters')
 * and may be overridden at runtime (e.g. tests) through register().
 * Unsupported couriers fail closed — no invented tracking behaviour.
 */
class CourierTrackingAdapterResolver
{
    /** @var array<string, CourierTrackingAdapter> */
    private array $overrides = [];

    public function __construct(
        private readonly Container $container,
    ) {
    }

    public function register(string $courierCode, CourierTrackingAdapter $adapter): void
    {
        $this->overrides[$this->normalize($courierCode)] = $adapter;
    }

    public function supports(?Courier $courier): bool
    {
        if ($courier === null) {
            return false;
        }

        return $this->supportsCourierCode((string) $courier->code);
    }

    public function supportsCourierCode(?string $courierCode): bool
    {
        $code = $this->normalize((string) $courierCode);

        if ($code === '') {
            return false;
        }

        if (isset($this->overrides[$code])) {
            return true;
        }

        $class = $this->configuredClass($code, (string) $courierCode);

        return is_string($class)
            && $class !== ''
            && is_a($class, CourierTrackingAdapter::class, true);
    }

    public function resolve(Courier $courier): CourierTrackingAdapter
    {
        $code = $this->normalize((string) $courier->code);

        if ($code !== '' && isset($this->overrides[$code])) {
            return $this->overrides[$code];
        }

        $class = $this->configuredClass($code, (string) $courier->code);

        if (! is_string($class) || $class === '' || ! is_a($class, CourierTrackingAdapter::class, true)) {
            throw ValidationException::withMessages([
                'tracking' => [
                    'Live courier tracking is not supported for this courier.',
                ],
            ]);
        }

        return $this->container->make($class);
    }

    private function configuredClass(string $normalizedCode, string $rawCode): mixed
    {
        /** @var array<string, mixed> $map */
        $map = (array) config('feeder.courier_tracking_adapters', []);

        return $map[$normalizedCode] ?? $map[$rawCode] ?? null;
    }

    private function normalize(string $courierCode): string
    {
        return strtoupper(trim($courierCode));
    }
}
