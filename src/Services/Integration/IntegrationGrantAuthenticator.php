<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Enums\IntegrationGrantStatus;
use Feeder\Core\Exceptions\Integration\IntegrationAuthException;
use Feeder\Core\Models\IntegrationClient;
use Feeder\Core\Models\IntegrationGrant;
use Feeder\Core\Support\Integration\IntegrationSecretHasher;
use Illuminate\Http\Request;

class IntegrationGrantAuthenticator
{
    /**
     * Resolve and validate the company authorization grant for the authenticated client.
     *
     * @param  bool  $allowRevoked  When true (revoke endpoint), return revoked grants for idempotent handling.
     */
    public function authenticate(
        Request $request,
        IntegrationClient $client,
        bool $allowRevoked = false,
    ): IntegrationGrant {
        $token = trim((string) $request->header('X-Feeder-Grant', ''));

        if ($token === '') {
            throw IntegrationAuthException::grantInvalid();
        }

        $hash = IntegrationSecretHasher::hashGrantToken($token);

        /** @var IntegrationGrant|null $grant */
        $grant = IntegrationGrant::query()
            ->with(['company.portal', 'client'])
            ->where('grant_token_hash', $hash)
            ->first();

        if ($grant === null && $this->tryPreviousToken($hash)) {
            $grant = IntegrationGrant::query()
                ->with(['company.portal', 'client'])
                ->where('grant_token_hash_previous', $hash)
                ->where('previous_token_expires_at', '>', now())
                ->first();
        }

        if ($grant === null) {
            throw IntegrationAuthException::grantInvalid();
        }

        if ((int) $grant->integration_client_id !== (int) $client->id) {
            // Mask cross-client grant probing
            throw IntegrationAuthException::grantInvalid();
        }

        if ($grant->environment_namespace !== $client->environment_namespace) {
            throw IntegrationAuthException::environmentMismatch();
        }

        $expectedNamespace = (string) config('feeder.integration.environment_namespace', '');
        if ($expectedNamespace !== '' && $grant->environment_namespace !== $expectedNamespace) {
            throw IntegrationAuthException::environmentMismatch();
        }

        $status = $grant->status instanceof IntegrationGrantStatus
            ? $grant->status
            : IntegrationGrantStatus::tryFrom((string) $grant->status);

        if ($status === IntegrationGrantStatus::REVOKED) {
            if ($allowRevoked) {
                return $grant;
            }

            throw IntegrationAuthException::grantRevoked();
        }

        if ($status === IntegrationGrantStatus::EXPIRED
            || ($grant->expires_at !== null && $grant->expires_at->isPast())
        ) {
            throw IntegrationAuthException::grantExpired();
        }

        if ($status !== IntegrationGrantStatus::ACTIVE) {
            throw IntegrationAuthException::grantInvalid();
        }

        return $grant;
    }

    private function tryPreviousToken(string $hash): bool
    {
        return IntegrationGrant::query()
            ->where('grant_token_hash_previous', $hash)
            ->where('previous_token_expires_at', '>', now())
            ->exists();
    }
}
