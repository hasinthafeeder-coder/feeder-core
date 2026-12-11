<?php

namespace Feeder\Core\Services\Supplier;

/**
 * Fixed supplier registration invitation URL helpers.
 * Independent of reseller referral codes and introducer bonus logic.
 */
class SupplierRegistrationInvitationService
{
    public const QUERY_PARAMETER = 'code';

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

    public function isConfigured(): bool
    {
        return $this->invitationCode() !== '' && $this->portalPublicBaseUrl() !== '';
    }

    public function registrationUrl(): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        return $this->portalPublicBaseUrl()
            .'/auth/register?'
            .http_build_query([self::QUERY_PARAMETER => $this->invitationCode()]);
    }

    public function matches(?string $providedCode): bool
    {
        $expected = $this->invitationCode();

        if ($expected === '' || $providedCode === null) {
            return false;
        }

        $provided = trim($providedCode);

        if ($provided === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }
}
