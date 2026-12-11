<?php

namespace Feeder\Core\Support;

/**
 * Maps normalized registration phones to iPromo country_code + numbers fields.
 */
final class RegistrationMobileGatewayNumber
{
    /**
     * @return array{country_code: string, numbers: string}|null
     */
    public static function fromNormalizedPhone(string $normalizedPhone, ?string $isoCode = null): ?array
    {
        $digits = preg_replace('/\D+/', '', $normalizedPhone) ?? '';

        if ($digits === '') {
            return null;
        }

        $iso = strtoupper((string) $isoCode);

        if ($iso === 'LK' || ($iso === '' && preg_match('/^0[1-9]\d{8}$/', $digits) === 1)) {
            if (! preg_match('/^0\d{9}$/', $digits)) {
                return null;
            }

            return [
                'country_code' => '94',
                'numbers' => substr($digits, 1),
            ];
        }

        if ($iso === 'MY' || ($iso === '' && preg_match('/^01\d{8,9}$/', $digits) === 1)) {
            if (! preg_match('/^0\d{9,10}$/', $digits)) {
                return null;
            }

            return [
                'country_code' => '60',
                'numbers' => substr($digits, 1),
            ];
        }

        return null;
    }
}
