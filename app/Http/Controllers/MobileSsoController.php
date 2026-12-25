<?php

namespace App\Http\Controllers;

use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Opens a portal page inside the mobile app's web view, signed in as the
 * app's user, from a one-time link the API gave out (it works once, for a
 * minute). The page then shows without the portal's own header and sidebar:
 * the app has its own.
 */
class MobileSsoController extends Controller
{
    public function open(Request $request, $token)
    {
        $data = Cache::pull('mobile_sso:'.hash('sha256', (string) $token));
        $user = ! empty($data) ? User::find($data['user_id']) : null;
        if (empty($user) || ! $user->canUseApi()) {
            abort(403, 'Unauthorized action.');
        }

        $web = Auth::guard('web');
        if ($web->check() && $web->id() != $user->id) {
            $web->logout();
        }
        $web->login($user);
        $request->session()->regenerate();
        $request->session()->put('in_mobile_app', true);

        return redirect($data['path']);
    }
}
