<?php

namespace App\Http\Controllers\Api\V1;

use App\BusinessLocation;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Menu;

/**
 * Sign-in for the mobile app and everything it needs to start: who the user
 * is, the business's formats, permissions, locations and the portal's own
 * sidebar menu (so the app's menu is the portal's, item for item).
 */
class AuthController extends ApiController
{
    /**
     * Username and password in, a personal access token out, under the same
     * rules as the web login (an inactive user or business is refused).
     */
    public function login(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
            'device_name' => 'nullable|string|max:100',
        ]);

        $user = User::where('username', $request->input('username'))->first();
        if (empty($user) || ! Auth::guard('web')->validate($request->only('username', 'password'))) {
            return response()->json(['message' => __('auth.failed')], 422);
        }
        if (! $user->canUseApi()) {
            return response()->json(['message' => __('lang_v1.login_not_allowed')], 403);
        }

        $name = 'Mobile: '.($request->input('device_name') ?: 'app');
        self::ensurePersonalAccessClient();
        $token = $user->createToken($name)->accessToken;

        return response()->json(['token' => $token, 'user' => $this->userData($user)]);
    }

    public function logout(Request $request)
    {
        $token = $request->user()->token();
        if (! empty($token)) {
            $token->revoke();
        }

        return response()->json(['success' => true]);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        $business = $user->business;
        $currency = $business->currency;
        $is_admin = $user->hasRole('Admin#'.$business->id);

        $locations = BusinessLocation::forDropdown($business->id, false, false, false);

        return response()->json([
            'user' => $this->userData($user) + ['is_admin' => $is_admin],
            'business' => [
                'id' => $business->id,
                'name' => $business->name,
                'logo_url' => ! empty($business->logo) ? asset('uploads/business_logos/'.$business->logo) : null,
                'time_zone' => $business->time_zone,
                'date_format' => $business->date_format,
                'time_format' => (int) $business->time_format,
                'sell_price_tax' => $business->sell_price_tax,
                'enabled_modules' => $business->enabled_modules ?? [],
                'currency' => [
                    'code' => $currency->code ?? null,
                    'symbol' => $currency->symbol ?? '',
                    'thousand_separator' => $currency->thousand_separator ?? ',',
                    'decimal_separator' => $currency->decimal_separator ?? '.',
                    'placement' => $business->currency_symbol_placement ?: 'before',
                    'precision' => (int) ($business->currency_precision ?? 2),
                ],
                'quantity_precision' => (int) ($business->quantity_precision ?? 2),
            ],
            'permissions' => $is_admin ? ['*'] : $user->getAllPermissions()->pluck('name')->values(),
            'locations' => collect($locations)->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name])->values(),
            'menu' => $this->menu($request),
        ]);
    }

    /**
     * A one-time link that opens a portal page signed in as this user (for
     * the pages the app shows in a web view). It works once, for a minute.
     */
    public function webLink(Request $request)
    {
        $path = (string) $request->input('path', '/home');
        // a path of this site only: no scheme, no host, no protocol-relative "//"
        if (! Str::startsWith($path, '/') || Str::startsWith($path, '//') || Str::contains($path, ['\\', "\n", "\r"])) {
            return response()->json(['message' => __('messages.something_went_wrong')], 422);
        }

        $token = Str::random(64);
        Cache::put('mobile_sso:'.hash('sha256', $token), ['user_id' => $request->user()->id, 'path' => $path], now()->addSeconds(60));

        return response()->json(['url' => url('/mobile/sso/'.$token)]);
    }

    private function userData(User $user): array
    {
        return [
            'id' => $user->id,
            'username' => $user->username,
            'name' => trim(implode(' ', array_filter([$user->surname, $user->first_name, $user->last_name]))),
            'email' => $user->email,
            'language' => $user->language,
        ];
    }

    /**
     * The portal's sidebar for this user, built by the portal's own menu code,
     * as a tree of {title, path, icon, children}.
     */
    private function menu(Request $request): array
    {
        app(\App\Http\Middleware\AdminSidebarMenu::class)->handle($request, fn () => null);
        $menu = Menu::instance('admin-sidebar-menu');
        if (empty($menu)) {
            return [];
        }

        // the app opens these with its own screens instead of the portal page
        $modules = \App\Api\Records\Registry::all();
        $map = function ($items) use (&$map, $modules) {
            $out = [];
            foreach ($items as $item) {
                if ($item->isDivider() || $item->isHeader() || $item->hidden()) {
                    continue;
                }
                $url = $item->getUrl();
                $path = $url ? (parse_url($url, PHP_URL_PATH) ?: '/') : null;
                $query = $url ? parse_url($url, PHP_URL_QUERY) : null;
                $children = $item->hasChilds() ? $map($item->getChilds()) : [];
                if ($item->hasChilds() && empty($children)) {
                    continue;
                }
                $out[] = [
                    'title' => html_entity_decode(strip_tags((string) $item->title)),
                    'path' => $path && empty($children) ? $path.($query ? '?'.$query : '') : null,
                    'route' => $path && empty($children) ? \App\Api\Records\Registry::routeFor($modules, $path, $query) : null,
                    'icon' => $item->icon ?? null,
                    'children' => $children,
                ];
            }

            return $out;
        };

        return $map($menu->getOrderedItems());
    }

    /**
     * Tokens need a Passport personal access client; an installation set up
     * without one gets it on the first sign-in instead of an error.
     */
    public static function ensurePersonalAccessClient(): void
    {
        $clients = app(\Laravel\Passport\ClientRepository::class);
        try {
            $clients->personalAccessClient('users');
        } catch (\RuntimeException $e) {
            $clients->createPersonalAccessGrantClient('Masar ERP personal access', 'users');
        }
    }
}
