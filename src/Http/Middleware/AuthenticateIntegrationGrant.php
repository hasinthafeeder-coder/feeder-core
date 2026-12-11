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

        $request->attributes->set('integration_grant', $grant);

        return $next($request);
    }
}
