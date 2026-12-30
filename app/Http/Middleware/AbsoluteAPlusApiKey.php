<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AbsoluteAPlusApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $configuredKey = (string) config('services.absolute_a_plus.api_key');
        $provided = (string) ($request->header('X-API-KEY')
            ?? $request->header('X-ABSOLUTE-A-PLUS-API-KEY')
            ?? '');

        if ($configuredKey === '' || $provided === '' || ! hash_equals($configuredKey, $provided)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized. Provide a valid X-API-KEY header.',
            ], 401);
        }

        return $next($request);
    }
}
