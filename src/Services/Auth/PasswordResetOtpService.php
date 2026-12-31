<?php

namespace Feeder\Core\Services\Auth;

use Feeder\Core\Contracts\Sms\SmsGatewayInterface;
use Feeder\Core\Exceptions\SmsGatewayException;
use Feeder\Core\Support\RegistrationMobileGatewayNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Cache-backed password-reset OTP challenges bound to portal + phone.
 *
 * The OTP is never returned to the caller. Failed guesses are counted.
 */
final class PasswordResetOtpService
{
    public const TTL_SECONDS = 300;

    public const MAX_VERIFY_ATTEMPTS = 5;

    public function __construct(
        private readonly SmsGatewayInterface $smsGateway,
    ) {}

    /**
     * @return array{expires_in: int}
     */
    public function issueAndSend(string $portal, string $phone, ?string $clientIp = null): array
    {
        $portal = $this->normalizePortal($portal);
        $phone = $this->normalizePhone($phone);

        $gateway = RegistrationMobileGatewayNumber::fromNormalizedPhone($phone);
        if ($gateway === null) {
            throw ValidationException::withMessages([
                'phone' => 'A valid mobile number is required to send OTP.',
            ]);
        }

        $this->ensureSendRateLimits($portal, $phone, $clientIp);

        $otp = (string) random_int(100000, 999999);
        $message = 'Your Feeder password reset code is '.$otp.'. It expires in 5 minutes.';

        try {
            $result = $this->smsGateway->send(
                $gateway['country_code'],
                $gateway['numbers'],
                $message,
            );
        } catch (SmsGatewayException $e) {
            throw ValidationException::withMessages([
                'phone' => $e->getMessage(),
            ]);
        }

        if (! $result->accepted) {
            throw ValidationException::withMessages([
                'phone' => $result->safeFailureReason
                    ?? 'Verification SMS could not be sent. Please try again.',
            ]);
        }

        Cache::put(
            $this->cacheKey($portal, $phone),
            [
                'hash' => Hash::make($otp),
                'verified' => false,
                'attempts' => 0,
                'portal' => $portal,
                'phone' => $phone,
                'expires_at' => now()->addSeconds(self::TTL_SECONDS)->toIso8601String(),
            ],
            now()->addSeconds(self::TTL_SECONDS),
        );

        $this->hitSendRateLimits($portal, $phone, $clientIp);

        return [
            'expires_in' => self::TTL_SECONDS,
        ];
    }

    public function verify(string $portal, string $phone, string $otp): bool
    {
        $portal = $this->normalizePortal($portal);
        $phone = $this->normalizePhone($phone);
        $cached = Cache::get($this->cacheKey($portal, $phone));

        if (! is_array($cached) || ! isset($cached['hash'])) {
            return false;
        }

        if (($cached['portal'] ?? null) !== $portal || ($cached['phone'] ?? null) !== $phone) {
            return false;
        }

        $attempts = (int) ($cached['attempts'] ?? 0);
        if ($attempts >= self::MAX_VERIFY_ATTEMPTS) {
            Cache::forget($this->cacheKey($portal, $phone));

            throw ValidationException::withMessages([
                'otp' => 'Too many invalid attempts. Please request a new OTP.',
            ]);
        }

        if (! Hash::check($otp, (string) $cached['hash'])) {
            $cached['attempts'] = $attempts + 1;

            if ($cached['attempts'] >= self::MAX_VERIFY_ATTEMPTS) {
                Cache::forget($this->cacheKey($portal, $phone));

                throw ValidationException::withMessages([
                    'otp' => 'Too many invalid attempts. Please request a new OTP.',
                ]);
            }

            Cache::put(
                $this->cacheKey($portal, $phone),
                $cached,
                now()->addSeconds(self::TTL_SECONDS),
            );

            return false;
        }

        $cached['verified'] = true;
        Cache::put(
            $this->cacheKey($portal, $phone),
            $cached,
            now()->addSeconds(self::TTL_SECONDS),
        );

        return true;
    }

    public function assertVerified(string $portal, string $phone): void
    {
        $portal = $this->normalizePortal($portal);
        $phone = $this->normalizePhone($phone);
        $cached = Cache::get($this->cacheKey($portal, $phone));

        if (! is_array($cached) || ($cached['verified'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'otp' => 'OTP is not verified or has expired. Please request a new OTP.',
            ]);
        }
    }

    public function clear(string $portal, string $phone): void
    {
        Cache::forget($this->cacheKey($this->normalizePortal($portal), $this->normalizePhone($phone)));
    }

    private function ensureSendRateLimits(string $portal, string $phone, ?string $clientIp): void
    {
        $phoneKey = 'password_reset_otp:send:phone:'.$portal.':'.$phone;
        if (RateLimiter::tooManyAttempts($phoneKey, 5)) {
            $seconds = RateLimiter::availableIn($phoneKey);

            throw ValidationException::withMessages([
                'phone' => "Too many OTP requests for this number. Try again in {$seconds} seconds.",
            ]);
        }

        if ($clientIp !== null && $clientIp !== '') {
            $ipKey = 'password_reset_otp:send:ip:'.$portal.':'.$clientIp;
            if (RateLimiter::tooManyAttempts($ipKey, 10)) {
                $seconds = RateLimiter::availableIn($ipKey);

                throw ValidationException::withMessages([
                    'phone' => "Too many OTP requests. Try again in {$seconds} seconds.",
                ]);
            }
        }
    }

    private function hitSendRateLimits(string $portal, string $phone, ?string $clientIp): void
    {
        RateLimiter::hit('password_reset_otp:send:phone:'.$portal.':'.$phone, 3600);

        if ($clientIp !== null && $clientIp !== '') {
            RateLimiter::hit('password_reset_otp:send:ip:'.$portal.':'.$clientIp, 3600);
        }
    }

    private function cacheKey(string $portal, string $phone): string
    {
        return 'password_reset_otp:'.$portal.':'.$phone;
    }

    private function normalizePortal(string $portal): string
    {
        return strtolower(trim($portal));
    }

    private function normalizePhone(string $phone): string
    {
        $normalized = trim($phone);

        if ($normalized === '') {
            throw ValidationException::withMessages([
                'phone' => 'Contact number is required.',
            ]);
        }

        return $normalized;
    }
}
