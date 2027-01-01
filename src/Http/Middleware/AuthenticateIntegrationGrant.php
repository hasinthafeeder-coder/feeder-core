<?php

namespace Feeder\Core\Http\Middleware;

use Closure;
use Feeder\Core\Exceptions\Integration\IntegrationAuthException;
use Feeder\Core\Models\IntegrationClient;
use Feeder\Core\Services\Integration\IntegrationGrantAuthenticator;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateIntegrationGrant
{
    public function __construct(
        private readonly IntegrationGrantAuthenticator $authenticator,
    ) {
    }

    public function handle(Request $request, Closure $next, string ...$options): Response
    {
        /** @var IntegrationClient|null $client */
        $client = $request->attributes->get('integration_client');

        if (! $client instanceof IntegrationClient) {
            return response()->json([
                'error' => [
                    'code' => 'SERVICE_UNAUTHORIZED',
                    'message' => 'Service credentials are invalid.',
                    'details' => (object) [],
                ],
                'meta' => [
                    'request_id' => (string) $request->attributes->get('integration_request_id', ''),
                ],
            ], 401);
        }

        $allowRevoked = in_array('allow_revoked', $options, true);

        try {
            $grant = $this->authenticator->authenticate($request, $client, $allowRevoked);
        } catch (IntegrationAuthException $exception) {
            return response()->json([
                'error' => [
                    'code' => $exception->errorCode->value,
                    'message' => $exception->getMessage(),
                    'details' => (object) [],
                ],
                'meta' => [
                    'request_id' => (string) $request->attributes->get('integration_request_id', ''),
                ],
            ], $exception->status);
        }

        $requiredScopes = [];
        foreach ($options as $option) {
            if ($option === 'allow_revoked' || $option === '') {
                continue;
            }

            $requiredScopes[] = str_starts_with($option, 'scope:')
                ? substr($option, 6)
                : $option;
        }

        foreach ($requiredScopes as $scope) {
            if (! $grant->hasScope($scope)) {
                return response()->json([
                    'error' => [
                        'code' => 'FORBIDDEN_SCOPE',
                        'message' => 'The grant does not include the required scope.',
                        'details' => (object) [],
                    ],
                    'meta' => [
                        'request_id' => (string) $request->attributes->get('integration_request_id', ''),
                    ],
                ], 403);
            }
        }

        $request->attributes->set('integration_grant', $grant);

        return $next($request);
    }
}
