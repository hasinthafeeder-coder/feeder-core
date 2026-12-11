<?php

namespace Feeder\Core\Services\Otp;

use Feeder\Core\Contracts\Sms\SmsGatewayInterface;
use Feeder\Core\Exceptions\SmsGatewayException;
use Feeder\Core\Support\RegistrationMobileGatewayNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Cache-backed registration OTP challenges bound to portal + normalized phone.
 *
 * Challenge and verified states are separate keys. A failed SMS send never
 * clears an existing valid challenge. Verified state is consumed after
 * successful registration step-one completion.
 */
final class RegistrationOtpChallengeService
{
    public function __construct(
        private readonly SmsGatewayInterface $smsGateway,
    ) {}

    /**
     * @return array{expires_in: int, resend_available_in: int}
     */
    public function issueAndSend(
        string $portal,
        string $normalizedPhone,
        ?string $isoCode = null,
        ?string $clientIp = null,
    ): array {
        $portal = $this->normalizePortal($portal);
        $phone = $this->assertPhone($normalizedPhone);
        $gateway = RegistrationMobileGatewayNumber::fromNormalizedPhone($phone, $isoCode);

        if ($gateway === null) {
            throw ValidationException::withMessages([
                'phone' => 'A valid mobile number is required to send OTP.',
            ]);
        }

        $this->ensureSendRateLimits($portal, $phone, $clientIp);

        $cooldownRemaining = $this->cooldownRemainingSeconds($portal, $phone);

        if ($cooldownRemaining > 0) {
            throw ValidationException::withMessages([
                'phone' => "Please wait {$cooldownRemaining} seconds before requesting another OTP.",
            ]);
        }

        $otp = $this->generateOtp();
        $message = $this->buildMessage($otp);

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

        $ttl = $this->challengeTtlSeconds();
        $expiresAt = now()->addSeconds($ttl);

        Cache::put(
            $this->challengeKey($portal, $phone),
            [
                'hash' => $this->hashOtp($otp),
                'attempts' => 0,
                'portal' => $portal,
                'phone' => $phone,
                'issued_at' => now()->toIso8601String(),
                'expires_at' => $expiresAt->getTimestamp(),
            ],
            $expiresAt,
        );

        Cache::forget($this->verifiedKey($portal, $phone));

        $cooldown = $this->resendCooldownSeconds();
        Cache::put(
            $this->cooldownKey($portal, $phone),
            now()->addSeconds($cooldown)->getTimestamp(),
            now()->addSeconds($cooldown),
        );

        $this->hitSendRateLimits($portal, $phone, $clientIp);

        return [
            'expires_in' => $ttl,
            'resend_available_in' => $cooldown,
        ];
    }

    public function verify(
        string $portal,
        string $normalizedPhone,
        string $otp,
        ?string $clientIp = null,
    ): bool {
        $portal = $this->normalizePortal($portal);
        $phone = $this->assertPhone($normalizedPhone);
        $otp = preg_replace('/\D+/', '', $otp) ?? '';

        $this->ensureVerifyRateLimits($portal, $phone, $clientIp);
        $this->hitVerifyRateLimits($portal, $phone, $clientIp);

        $challenge = Cache::get($this->challengeKey($portal, $phone));

        if (! is_array($challenge) || ! isset($challenge['hash'])) {
            return false;
        }

        if (($challenge['portal'] ?? null) !== $portal || ($challenge['phone'] ?? null) !== $phone) {
            return false;
        }

        $attempts = (int) ($challenge['attempts'] ?? 0);
        $maxAttempts = $this->maxVerifyAttempts();

        if ($attempts >= $maxAttempts) {
            Cache::forget($this->challengeKey($portal, $phone));

            throw ValidationException::withMessages([
                'otp' => 'Too many invalid attempts. Please request a new OTP.',
            ]);
        }

        if (! hash_equals((string) $challenge['hash'], $this->hashOtp($otp))) {
            $challenge['attempts'] = $attempts + 1;

            if ($challenge['attempts'] >= $maxAttempts) {
                Cache::forget($this->challengeKey($portal, $phone));

                throw ValidationException::withMessages([
                    'otp' => 'Too many invalid attempts. Please request a new OTP.',
                ]);
            }

            $remainingSeconds = $this->remainingChallengeSeconds($challenge);

            if ($remainingSeconds <= 0) {
                Cache::forget($this->challengeKey($portal, $phone));

                return false;
            }

            Cache::put(
                $this->challengeKey($portal, $phone),
                $challenge,
                now()->addSeconds($remainingSeconds),
            );

            return false;
        }

        Cache::forget($this->challengeKey($portal, $phone));
        Cache::put(
            $this->verifiedKey($portal, $phone),
            [
                'portal' => $portal,
                'phone' => $phone,
                'verified_at' => now()->toIso8601String(),
            ],
            now()->addSeconds($this->verifiedTtlSeconds()),
        );

        return true;
    }

    public function isVerified(string $portal, string $normalizedPhone): bool
    {
        $portal = $this->normalizePortal($portal);
        $phone = $this->assertPhone($normalizedPhone);
        $verified = Cache::get($this->verifiedKey($portal, $phone));

        return is_array($verified)
            && ($verified['portal'] ?? null) === $portal
            && ($verified['phone'] ?? null) === $phone;
    }

    public function consumeVerified(string $portal, string $normalizedPhone): void
    {
        $portal = $this->normalizePortal($portal);
        $phone = $this->assertPhone($normalizedPhone);

        Cache::forget($this->verifiedKey($portal, $phone));
        Cache::forget($this->challengeKey($portal, $phone));
        Cache::forget($this->cooldownKey($portal, $phone));
    }

    public function clear(string $portal, string $normalizedPhone): void
    {
        $this->consumeVerified($portal, $normalizedPhone);
    }

    public function cooldownRemainingSeconds(string $portal, string $normalizedPhone): int
    {
        $portal = $this->normalizePortal($portal);
        $phone = $this->assertPhone($normalizedPhone);
        $until = Cache::get($this->cooldownKey($portal, $phone));

        if (! is_numeric($until)) {
            return 0;
        }

        return max(0, (int) $until - now()->getTimestamp());
    }

    private function generateOtp(): string
    {
        $length = max(4, min(8, (int) config('feeder.sms.otp.length', 6)));
        $max = (10 ** $length) - 1;
        $min = 10 ** ($length - 1);

        return (string) random_int($min, $max);
    }

    private function hashOtp(string $otp): string
    {
        return hash_hmac('sha256', $otp, (string) config('app.key'));
    }

    private function buildMessage(string $otp): string
    {
        $template = (string) config(
            'feeder.sms.ipromo.otp_message_template',
            'Your Feeder verification code is {otp}. It expires in 5 minutes.'
        );

        return str_replace('{otp}', $otp, $template);
    }

    private function ensureSendRateLimits(string $portal, string $phone, ?string $clientIp): void
    {
        if (RateLimiter::tooManyAttempts($this->sendPhoneLimiterKey($portal, $phone), $this->sendMaxPerPhone())) {
            $seconds = RateLimiter::availableIn($this->sendPhoneLimiterKey($portal, $phone));

            throw ValidationException::withMessages([
                'phone' => "Too many OTP requests for this number. Try again in {$seconds} seconds.",
            ]);
        }

        if ($clientIp !== null && $clientIp !== ''
            && RateLimiter::tooManyAttempts($this->sendIpLimiterKey($portal, $clientIp), $this->sendMaxPerIp())) {
            $seconds = RateLimiter::availableIn($this->sendIpLimiterKey($portal, $clientIp));

            throw ValidationException::withMessages([
                'phone' => "Too many OTP requests. Try again in {$seconds} seconds.",
            ]);
        }
    }

    private function hitSendRateLimits(string $portal, string $phone, ?string $clientIp): void
    {
        RateLimiter::hit($this->sendPhoneLimiterKey($portal, $phone), $this->sendDecaySeconds());

        if ($clientIp !== null && $clientIp !== '') {
            RateLimiter::hit($this->sendIpLimiterKey($portal, $clientIp), $this->sendDecaySeconds());
        }
    }

    private function ensureVerifyRateLimits(string $portal, string $phone, ?string $clientIp): void
    {
        if (RateLimiter::tooManyAttempts($this->verifyPhoneLimiterKey($portal, $phone), $this->verifyMaxPerPhone())) {
            $seconds = RateLimiter::availableIn($this->verifyPhoneLimiterKey($portal, $phone));

            throw ValidationException::withMessages([
                'otp' => "Too many verification attempts. Try again in {$seconds} seconds.",
            ]);
        }

        if ($clientIp !== null && $clientIp !== ''
            && RateLimiter::tooManyAttempts($this->verifyIpLimiterKey($portal, $clientIp), $this->verifyMaxPerIp())) {
            $seconds = RateLimiter::availableIn($this->verifyIpLimiterKey($portal, $clientIp));

            throw ValidationException::withMessages([
                'otp' => "Too many verification attempts. Try again in {$seconds} seconds.",
            ]);
        }
    }

    private function hitVerifyRateLimits(string $portal, string $phone, ?string $clientIp): void
    {
        RateLimiter::hit($this->verifyPhoneLimiterKey($portal, $phone), $this->verifyDecaySeconds());

        if ($clientIp !== null && $clientIp !== '') {
            RateLimiter::hit($this->verifyIpLimiterKey($portal, $clientIp), $this->verifyDecaySeconds());
        }
    }

    private function normalizePortal(string $portal): string
    {
        return strtolower(trim($portal));
    }

    private function assertPhone(string $phone): string
    {
        $normalized = trim($phone);

        if ($normalized === '') {
            throw ValidationException::withMessages([
                'phone' => 'Contact number is required.',
            ]);
        }

        return $normalized;
    }

    private function challengeKey(string $portal, string $phone): string
    {
        return "registration_otp:challenge:{$portal}:{$phone}";
    }

    private function verifiedKey(string $portal, string $phone): string
    {
        return "registration_otp:verified:{$portal}:{$phone}";
    }

    private function cooldownKey(string $portal, string $phone): string
    {
        return "registration_otp:cooldown:{$portal}:{$phone}";
    }

    private function sendPhoneLimiterKey(string $portal, string $phone): string
    {
        return "registration_otp:send:phone:{$portal}:{$phone}";
    }

    private function sendIpLimiterKey(string $portal, string $ip): string
    {
        return "registration_otp:send:ip:{$portal}:{$ip}";
    }

    private function verifyPhoneLimiterKey(string $portal, string $phone): string
    {
        return "registration_otp:verify:phone:{$portal}:{$phone}";
    }

    private function verifyIpLimiterKey(string $portal, string $ip): string
    {
        return "registration_otp:verify:ip:{$portal}:{$ip}";
    }

    /**
     * @param  array<string, mixed>  $challenge
     */
    private function remainingChallengeSeconds(array $challenge): int
    {
        $expiresAt = (int) ($challenge['expires_at'] ?? 0);

        if ($expiresAt <= 0) {
            return $this->challengeTtlSeconds();
        }

        return max(0, $expiresAt - now()->getTimestamp());
    }

    private function challengeTtlSeconds(): int
    {
        return max(60, (int) config('feeder.sms.otp.ttl_seconds', 300));
    }

    private function verifiedTtlSeconds(): int
    {
        return max(300, (int) config('feeder.sms.otp.verified_ttl_seconds', 1800));
    }

    private function resendCooldownSeconds(): int
    {
        return max(30, (int) config('feeder.sms.otp.resend_cooldown_seconds', 60));
    }

    private function maxVerifyAttempts(): int
    {
        return max(1, (int) config('feeder.sms.otp.max_verify_attempts', 5));
    }

    private function sendMaxPerPhone(): int
    {
        return max(1, (int) config('feeder.sms.otp.send_max_attempts_per_phone', 5));
    }

    private function sendMaxPerIp(): int
    {
        return max(1, (int) config('feeder.sms.otp.send_max_attempts_per_ip', 10));
    }

    private function sendDecaySeconds(): int
    {
        return max(60, (int) config('feeder.sms.otp.send_decay_seconds', 3600));
    }

    private function verifyMaxPerPhone(): int
    {
        return max(1, (int) config('feeder.sms.otp.verify_max_attempts_per_phone', 15));
    }

    private function verifyMaxPerIp(): int
    {
        return max(1, (int) config('feeder.sms.otp.verify_max_attempts_per_ip', 30));
    }

    private function verifyDecaySeconds(): int
    {
        return max(60, (int) config('feeder.sms.otp.verify_decay_seconds', 3600));
    }
}
