<?php

namespace Feeder\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureIntegrationFeatureEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if ((bool) config('feeder.integration.feature_disabled', false)) {
            return response()->json([
                'error' => [
                    'code' => 'FEATURE_DISABLED',
                    'message' => 'The integration API is disabled.',
                    'details' => (object) [],
                ],
                'meta' => [
                    'request_id' => (string) $request->attributes->get('integration_request_id', ''),
                ],
            ], 503);
        }

        return $next($request);
    }
}
