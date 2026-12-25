<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class ApiTokenController extends Controller
{
    public function index()
    {
        if (! auth()->user()->can('api_token.manage')) {
            abort(403, 'Unauthorized action.');
        }

        $tokens = auth()->user()->tokens()
            ->where('revoked', false)
            ->orderBy('created_at', 'desc')
            ->get();

        return view('api_tokens.index')->with(compact('tokens'));
    }

    public function store(Request $request)
    {
        if (! auth()->user()->can('api_token.manage')) {
            abort(403, 'Unauthorized action.');
        }

        $request->validate(['name' => 'required|max:191']);

        try {
            \App\Http\Controllers\Api\V1\AuthController::ensurePersonalAccessClient();
            $result = auth()->user()->createToken($request->input('name'));

            // Shown once; only a hash-equivalent (the JWT id) is kept server-side.
            return redirect()->action([\App\Http\Controllers\ApiTokenController::class, 'index'])
                ->with('new_api_token', $result->accessToken)
                ->with('status', ['success' => true, 'msg' => __('api_token.created')]);
        } catch (\RuntimeException $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return redirect()->action([\App\Http\Controllers\ApiTokenController::class, 'index'])
                ->with('status', ['success' => false, 'msg' => __('api_token.not_configured')]);
        }
    }

    public function destroy($id)
    {
        if (! auth()->user()->can('api_token.manage')) {
            abort(403, 'Unauthorized action.');
        }

        $token = auth()->user()->tokens()->where('id', $id)->firstOrFail();
        $token->revoke();

        return ['success' => true, 'msg' => __('api_token.revoked')];
    }
}
