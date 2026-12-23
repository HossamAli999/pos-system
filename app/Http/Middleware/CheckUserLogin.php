<?php

namespace App\Http\Middleware;

use Closure;

class CheckUserLogin
{
    /**
     * An open session holds only while its user may still log in: the
     * conditions of a fresh login (LoginController::authenticated) and of
     * the API (User::canUseApi) - a staff user allowed to log in, active, in
     * an active business. A user deactivated while working is signed out on
     * their next request, not when their session happens to expire.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $user = $request->user();
        if (empty($user) || ! $user->canUseApi()) {
            $message = empty($user->business) || $user->business->is_active ? __('lang_v1.user_inactive') : __('lang_v1.business_inactive');
            \Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->ajax() || $request->expectsJson()) {
                return response()->json(['success' => false, 'msg' => $message], 401);
            }

            return redirect('/login')->with('status', ['success' => 0, 'msg' => $message]);
        }

        return $next($request);
    }
}
