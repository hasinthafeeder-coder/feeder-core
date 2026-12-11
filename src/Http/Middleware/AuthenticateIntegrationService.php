<?php

namespace Feeder\Core\Http\Middleware;

use Closure;
use Feeder\Core\Exceptions\Integration\IntegrationAuthException;
use Feeder\Core\Services\Integration\IntegrationServiceAuthenticator;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateIntegrationService
{
    public function __construct(
        private readonly IntegrationServiceAuthenticator $authenticator,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $result = $this->authenticator->authenticate($request);
        } catch (IntegrationAuthException $exception) {
            return $this->errorResponse($exception, $request);
        }

        $request->attributes->set('integration_client', $result['client']);
        $request->attributes->set('integration_request_id', $this->requestId($request));

        return $next($request);
    }

    private function errorResponse(IntegrationAuthException $exception, Request $request): Response
    {
        return response()->json([
            'error' => [
                'code' => $exception->errorCode->value,
                'message' => $exception->getMessage(),
                'details' => (object) [],
            ],
            'meta' => [
                'request_id' => $this->requestId($request),
            ],
        ], $exception->status);
    }

    private function requestId(Request $request): string
    {
        $existing = $request->attributes->get('integration_request_id');
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $header = trim((string) $request->header('X-Request-Id', ''));
        if ($header !== '') {
            return substr($header, 0, 64);
        }

        return 'req_'.bin2hex(random_bytes(8));
    }
}
