<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;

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
}
