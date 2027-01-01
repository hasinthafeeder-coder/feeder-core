<?php

namespace Feeder\Core\Services\Supplier;

/**
 * Fixed supplier registration invitation URL helpers.
 * Independent of reseller referral codes and introducer bonus logic.
 */
class SupplierRegistrationInvitationService
{
    public const ROUTE_PARAMETER = 'invitationKey';

    public const SESSION_KEY = 'supplier_registration_invitation_key';

    public const INVITATION_KEY_PATTERN = '/^\d{4}$/';

    public function invitationCode(): string
    {
        return trim((string) config('feeder.supplier_registration.invitation_code', ''));
    }

    public function portalPublicBaseUrl(): string
    {
        $configured = trim((string) config('feeder.supplier_registration.portal_public_url', ''));

        if ($configured === '') {
            return '';
        }

        return rtrim($configured, '/');
    }

    /**
     * Supplier portal registration can proceed when a four-digit invitation key is configured.
     * The public portal URL is required only to build the admin copyable link.
     */
    public function hasConfiguredInvitationKey(): bool
    {
        return preg_match(self::INVITATION_KEY_PATTERN, $this->invitationCode()) === 1;
    }

    public function isConfigured(): bool
    {
        return $this->hasConfiguredInvitationKey() && $this->portalPublicBaseUrl() !== '';
    }

    public function registrationUrl(): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        return $this->portalPublicBaseUrl().'/auth/register/'.$this->invitationCode();
    }

    public function matches(?string $providedCode): bool
    {
        if (! $this->hasConfiguredInvitationKey() || $providedCode === null) {
            return false;
        }

        $provided = trim($providedCode);

        if (preg_match(self::INVITATION_KEY_PATTERN, $provided) !== 1) {
            return false;
        }

        return hash_equals($this->invitationCode(), $provided);
    }
}
