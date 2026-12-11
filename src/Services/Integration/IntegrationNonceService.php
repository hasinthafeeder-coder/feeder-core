<?php

namespace Feeder\Core\Services\Integration;

use Feeder\Core\Exceptions\Integration\IntegrationAuthException;
use Feeder\Core\Models\IntegrationClient;
use Feeder\Core\Models\IntegrationRequestNonce;
use Feeder\Core\Support\Integration\IntegrationDatabaseErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class IntegrationNonceService
{
    public function consume(IntegrationClient $client, string $nonce, int $ttlSeconds): void
    {
        $nonce = trim($nonce);

        if ($nonce === '' || strlen($nonce) > 128) {
            throw IntegrationAuthException::replayDetected();
        }

        $expiresAt = now()->addSeconds(max(60, $ttlSeconds));

        try {
            DB::table('integration_request_nonces')->insert([
                'integration_client_id' => $client->id,
                'nonce' => $nonce,
                'expires_at' => $expiresAt,
                'created_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if (IntegrationDatabaseErrors::isUniqueViolation($exception)) {
                throw IntegrationAuthException::replayDetected();
            }

            throw $exception;
        }
    }

    public function purgeExpired(): int
    {
        return IntegrationRequestNonce::query()
            ->where('expires_at', '<', now())
            ->delete();
    }
}
