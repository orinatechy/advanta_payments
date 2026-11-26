<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireSecurePaymentQuery
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->isProduction() && config('payments.query.require_https') && ! $request->isSecure()) {
            return response()->json([
                'success' => false,
                'message' => 'HTTPS is required for this endpoint.',
            ], 426, ['Cache-Control' => 'no-store']);
        }

        $response = $next($request);

        if (app()->isProduction() && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
