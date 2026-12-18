<?php

namespace App\Http\Middleware;

use Closure;

/**
 * API tokens outlive the account they were made for: refuse them once the
 * user is deactivated, loses login access or the business is suspended,
 * as the web login would.
 */
class ApiUserActive
{
    public function handle($request, Closure $next)
    {
        if (empty($request->user()) || ! $request->user()->canUseApi()) {
            abort(403, 'Unauthorized action.');
        }

        return $next($request);
    }
}
