<?php

namespace App\CsBot\Desk;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The desk API answers one caller, Sokasistem's server, which holds the token. With no token set it is off. */
class DeskToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('csbot.desk.token');

        if ($token === '') {
            return response()->json(['message' => 'API CS Bot belum diaktifkan.', 'reason' => 'off'], 503);
        }

        if (! hash_equals($token, (string) $request->bearerToken())) {
            return response()->json(['message' => 'Token tidak dikenal.', 'reason' => 'unauthorized'], 401);
        }

        return $next($request);
    }
}
