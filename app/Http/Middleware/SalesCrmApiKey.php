<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared-secret check for the Natdemy Sales CRM -> CRM sync API.
 * Uses the same key as the existing CRM_API_KEY (services.lms.api_key).
 */
class SalesCrmApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $configuredKey = (string) config('services.lms.api_key');
        $provided = (string) ($request->header('X-CRM-API-KEY') ?? $request->header('X-Api-Key') ?? '');

        if ($configuredKey === '' || ! hash_equals($configuredKey, $provided)) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized. Provide a valid X-CRM-API-KEY header.',
            ], 401);
        }

        return $next($request);
    }
}
