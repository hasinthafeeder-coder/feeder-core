<?php

namespace Feeder\Core\Support\Integration;

final class IntegrationSecretHasher
{
    public static function hashSecret(string $secret): string
    {
        return password_hash($secret, PASSWORD_ARGON2ID);
    }

    public static function verifySecret(string $secret, string $hash): bool
    {
        if ($secret === '' || $hash === '') {
            return false;
        }

        return password_verify($secret, $hash);
    }

    public static function hashGrantToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
