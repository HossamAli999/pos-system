<?php

namespace App\Http\Middleware;

use Closure;

class ForceJsonResponse
{
    /**
     * API clients often omit Accept; without it auth failures redirect to the
     * login page and abort(403) renders HTML instead of a JSON error.
     */
    public function handle($request, Closure $next)
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
