<?php

namespace App\Http\Middleware;

use App\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Refuses a transaction (or one of its payments) at a location the user is
 * not permitted to: the lists already hide those, this stops reaching them
 * by id. Each argument names a route parameter; ":payment" marks one that
 * holds a payment id instead of a transaction id, and ":transfer" a stock
 * transfer, which the user may reach from either of its two locations, e.g.
 *
 *   ->middleware('transaction.location:id')
 *   ->middleware('transaction.location:payment:payment')
 *
 * A parameter the route does not have (a resource's index or create) is
 * skipped, and so is an id that is not found: the controller answers that.
 */
class TransactionLocationAccess
{
    public function handle(Request $request, Closure $next, ...$params)
    {
        $user = $request->user();
        if (empty($user) || $user->permitted_locations() === 'all') {
            return $next($request);
        }

        foreach ($params as $param) {
            [$name, $kind] = array_pad(explode(':', $param, 2), 2, 'transaction');
            $id = $request->route($name);
            if (! is_numeric($id)) {
                continue;
            }

            if ($kind === 'transfer') {
                // the sending side and the receiving side
                $locations = DB::table('transactions as t')->where('t.business_id', $user->business_id)
                    ->where(function ($q) use ($id) {
                        $q->where('t.id', $id)->orWhere('t.transfer_parent_id', $id);
                    })
                    ->pluck('t.location_id')->filter()->all();
            } else {
                $query = $kind === 'payment'
                    ? DB::table('transaction_payments as tp')->join('transactions as t', 't.id', '=', 'tp.transaction_id')->where('tp.id', $id)
                    : DB::table('transactions as t')->where('t.id', $id);
                $locations = array_filter([$query->where('t.business_id', $user->business_id)->value('t.location_id')]);
            }

            if (! empty($locations) && ! collect($locations)->contains(fn ($l) => User::can_access_this_location($l, $user->business_id))) {
                abort(403, __('lang_v1.error_location_not_permitted'));
            }
        }

        return $next($request);
    }
}
