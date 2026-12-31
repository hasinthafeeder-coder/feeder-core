<?php

namespace Feeder\Core\Http\Middleware;

use Closure;
use Feeder\Core\Models\IntegrationGrant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class ThrottleIntegrationGrant
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var IntegrationGrant|null $grant */
        $grant = $request->attributes->get('integration_grant');
        if (! $grant instanceof IntegrationGrant) {
            return $next($request);
        }

        $perMinute = max(1, (int) config('feeder.integration.rate_limit_per_minute', 120));
        $key = 'integration-grant:'.$grant->uuid;

        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            return response()->json([
                'error' => [
                    'code' => 'RATE_LIMITED',
                    'message' => 'Too many requests for this grant. Retry later.',
                    'details' => (object) [],
                ],
                'meta' => [
                    'request_id' => (string) $request->attributes->get('integration_request_id', ''),
                ],
            ], 429);
        }

        RateLimiter::hit($key, 60);

        return $next($request);
    }
}
