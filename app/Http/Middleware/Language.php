<?php

namespace App\Http\Middleware;

use App;
use Closure;

class Language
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
        $locale = config('app.locale');
        $language = $request->session()->get('user.language');
        if (! empty($language) && array_key_exists($language, config('constants.langs'))) {
            $locale = $language;
        }
        App::setLocale($locale);

        return $next($request);
    }
}
