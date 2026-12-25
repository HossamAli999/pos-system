<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\App;

/**
 * Gives an API request (the mobile app) the same context a portal page has:
 * the session data the Utils read (user, business, currency, financial year)
 * in a session that lives only for this request, the business's time zone and
 * the user's language (or the app's, from Accept-Language). So the API runs
 * the very same calculations, checks and journal postings as the portal.
 */
class ApiBusinessContext
{
    public function handle($request, Closure $next)
    {
        config(['session.driver' => 'array']);
        $session = app('session')->driver();
        $session->start();
        $request->setLaravelSession($session);

        // the portal's own session setup, unchanged
        app(SetSessionData::class)->handle($request, fn () => null);

        $timezone = session('business.time_zone') ?: config('app.timezone');
        config(['app.timezone' => $timezone]);
        date_default_timezone_set($timezone);

        $langs = array_keys(config('constants.langs', []));
        $wanted = substr((string) $request->header('Accept-Language'), 0, 2);
        $locale = in_array($wanted, $langs) ? $wanted : (session('user.language') ?: config('app.locale'));
        App::setLocale(in_array($locale, $langs) ? $locale : config('app.locale'));

        return $next($request);
    }
}
