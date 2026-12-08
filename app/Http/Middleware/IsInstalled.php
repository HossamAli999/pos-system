<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Cache;

class IsInstalled
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        // The web installer was removed; without a .env the app is simply not
        // configured, so say so instead of redirecting to a route that no
        // longer exists.
        if (! file_exists(base_path('.env'))) {
            abort(503, 'Application is not configured: create the .env file (see README).');
        }

        return $next($request);
    }
}
