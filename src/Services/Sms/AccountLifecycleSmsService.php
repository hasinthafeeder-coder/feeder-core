<?php

namespace Feeder\Core\Services\Sms;

use Feeder\Core\Contracts\Sms\SmsGatewayInterface;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Exceptions\SmsGatewayException;
use Feeder\Core\Models\User;
use Feeder\Core\Support\RegistrationMobileGatewayNumber;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends account-lifecycle SMS messages through the existing iPromo gateway.
 *
 * Failures are logged and swallowed so registration and approval are not rolled back.
 * Provider acceptance is treated as processing acceptance, not handset delivery.
 */
final class AccountLifecycleSmsService
{
    public function __construct(
        private readonly SmsGatewayInterface $smsGateway,
    ) {}

    public static function resellerPendingReviewMessage(string $accountName): string
    {
        return 'Hi '.$accountName.'! Your Feeder Reseller Account is under review. This will only take a few hours. We will activate your account and send you a confirmation SMS.';
    }

    public static function supplierPendingReviewMessage(string $accountName): string
    {
        return 'Hi '.$accountName.'! Your Feeder Supplier Account is under review. This will only take a few hours. We will activate your account and send you a confirmation SMS.';
    }

    public static function resellerActivationMessage(string $accountName): string
    {
        return 'Hi, '.$accountName.', Welcome to Feeder Reseller portal. Thank you again for being a part of our community. Your Account has been verified and now activated.';
    }

    public static function supplierActivationMessage(string $accountName): string
    {
        return 'Hi, '.$accountName.', Welcome to Feeder Supplier portal. Thank you again for being a part of our community. Your Account has been verified and now activated.';
    }

    public function sendResellerPendingReview(User $user): void
    {
        $this->sendForStatus(
            $user,
            UserStatus::PENDING,
            'reseller',
            'pending_review',
            fn (string $accountName): string => self::resellerPendingReviewMessage($accountName),
        );
    }

    public function sendSupplierPendingReview(User $user): void
    {
        $this->sendForStatus(
            $user,
            UserStatus::PENDING,
            'supplier',
            'pending_review',
            fn (string $accountName): string => self::supplierPendingReviewMessage($accountName),
        );
    }

    public function sendResellerActivation(User $user): void
    {
        $this->sendForStatus(
            $user,
            UserStatus::ACTIVE,
            'reseller',
            'activation',
            fn (string $accountName): string => self::resellerActivationMessage($accountName),
        );
    }

    public function sendSupplierActivation(User $user): void
    {
        $this->sendForStatus(
            $user,
            UserStatus::ACTIVE,
            'supplier',
            'activation',
            fn (string $accountName): string => self::supplierActivationMessage($accountName),
        );
    }

    /**
     * @param  callable(string): string  $messageFactory
     */
    private function sendForStatus(
        User $user,
        UserStatus $requiredStatus,
        string $accountType,
        string $event,
        callable $messageFactory,
    ): void {
        try {
            $user->loadMissing(['profile', 'company.operationMarket.country']);

            if ($this->statusOf($user) !== $requiredStatus) {
                return;
            }

            $accountName = $this->accountName($user);

            if ($accountName === '') {
                Log::warning('Account lifecycle SMS skipped because the account name is missing.', [
                    'account_type' => $accountType,
                    'event' => $event,
                    'user_uuid' => $user->uuid,
                ]);

                return;
            }

            $phone = trim((string) $user->phone);
            $isoCode = $user->company?->operationMarket?->country?->iso_code;
            $gatewayNumber = RegistrationMobileGatewayNumber::fromNormalizedPhone(
                $phone,
                is_string($isoCode) ? $isoCode : null,
            );

            if ($gatewayNumber === null) {
                Log::warning('Account lifecycle SMS skipped because the personal mobile number is invalid.', [
                    'account_type' => $accountType,
                    'event' => $event,
                    'user_uuid' => $user->uuid,
                ]);

                return;
            }

            $result = $this->smsGateway->send(
                $gatewayNumber['country_code'],
                $gatewayNumber['numbers'],
                $messageFactory($accountName),
            );

            if (! $result->accepted) {
                Log::warning('Account lifecycle SMS was not accepted by the gateway.', [
                    'account_type' => $accountType,
                    'event' => $event,
                    'user_uuid' => $user->uuid,
                    'provider_status' => $result->providerStatus,
                    'provider_status_code' => $result->providerStatusCode,
                ]);
            }
        } catch (SmsGatewayException $exception) {
            Log::warning('Account lifecycle SMS could not be sent.', [
                'account_type' => $accountType,
                'event' => $event,
                'user_uuid' => $user->uuid,
                'reason' => $exception->getMessage(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Account lifecycle SMS failed unexpectedly.', [
                'account_type' => $accountType,
                'event' => $event,
                'user_uuid' => $user->uuid,
                'error' => $exception::class,
            ]);
        }
    }

    private function accountName(User $user): string
    {
        return trim((string) ($user->profile?->first_name ?? '').' '.(string) ($user->profile?->last_name ?? ''));
    }

    private function statusOf(User $user): ?UserStatus
    {
        if ($user->status instanceof UserStatus) {
            return $user->status;
        }

        return UserStatus::tryFrom((string) $user->status);
    }
}
