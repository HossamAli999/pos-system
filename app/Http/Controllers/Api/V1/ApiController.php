<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class ApiController extends Controller
{
    protected function businessId()
    {
        return auth()->user()->business_id;
    }

    protected function requireAny(array $permissions)
    {
        foreach ($permissions as $permission) {
            if (auth()->user()->can($permission)) {
                return;
            }
        }

        abort(403, 'Unauthorized action.');
    }

    protected function perPage()
    {
        return min(max((int) request()->input('per_page', 25), 1), 100);
    }

    protected function paginated($paginator, callable $map)
    {
        return response()->json([
            'data' => collect($paginator->items())->map($map)->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * Posts a form to a portal controller as the portal page would, inside
     * this API request: same session, user, checks and saving code. Returns
     * the portal's outcome as ['success' => bool, 'msg' => string, 'response' => mixed],
     * whether the controller answered with JSON, an array or a redirect
     * carrying a status message.
     */
    protected function portal(Request $request, string $uri, array $form, callable $call, bool $ajax = false): array
    {
        // as the web middleware leaves a posted form: trimmed, and empty fields null;
        // numbers as the user would type them, in the business's own format
        // (the forms read 12.5 as 125 where the dot separates thousands)
        $decimal = session('currency')['decimal_separator'] ?? '.';
        array_walk_recursive($form, function (&$value) use ($decimal) {
            if (is_string($value)) {
                $value = trim($value);
                $value = $value === '' ? null : $value;
            } elseif (is_float($value) && $decimal !== '.') {
                $value = rtrim(rtrim(number_format($value, 8, $decimal, ''), '0'), $decimal);
            }
        });
        $sub = Request::create($uri, 'POST', $form);
        $sub->setLaravelSession($request->session());
        $sub->setUserResolver(fn () => $request->user());
        if ($ajax) {
            $sub->headers->set('X-Requested-With', 'XMLHttpRequest');
        }
        $request->session()->forget('status');
        app()->instance('request', $sub);
        try {
            $response = $call($sub);
        } finally {
            app()->instance('request', $request);
        }

        $status = null;
        if ($response instanceof \Illuminate\Http\JsonResponse) {
            $status = $response->getData(true);
        } elseif (is_array($response)) {
            $status = $response;
        } else {
            $status = $request->session()->get('status');
        }

        return [
            'success' => ! empty($status['success']),
            'msg' => $status['msg'] ?? ($status['message'] ?? null),
            'response' => $response,
        ];
    }

    /** A date and time in the business's own format, as the portal forms send it. */
    protected function formDate($date = null): string
    {
        $time = session('business.time_format') == 12 ? 'h:i A' : 'H:i';

        return \Carbon::parse($date ?? now())->format(session('business.date_format').' '.$time);
    }

    /** The answer for a portal form that refused to save. */
    protected function refused(array $result, int $status = 422)
    {
        return response()->json(['message' => $result['msg'] ?: __('messages.something_went_wrong')], $status);
    }

    /**
     * Matches a scanned barcode with an SKU exactly. Some phones read a
     * 12-digit UPC as a 13-digit EAN with a zero before it, and some the
     * other way round, so both spellings are the same code.
     */
    protected function exactCode($code): callable
    {
        $code = trim((string) $code);
        $codes = [$code];
        if (ctype_digit($code) && strlen($code) == 13 && $code[0] === '0') {
            $codes[] = substr($code, 1);
        } elseif (ctype_digit($code) && strlen($code) == 12) {
            $codes[] = '0'.$code;
        }

        return fn ($w) => $w->whereIn('variations.sub_sku', $codes)->orWhereIn('p.sku', $codes);
    }

    /** Refuses a location of another business or one the user may not use. */
    protected function assertLocation($location_id): void
    {
        if (empty($location_id) || ! \App\User::can_access_this_location($location_id, $this->businessId())) {
            abort(403, 'Unauthorized action.');
        }
    }
}
