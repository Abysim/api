<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * After auth:api: only the owner's bearer token with the mcp:use scope reaches the MCP server. A bearer token is
 * required because Passport's guard also accepts its laravel_token cookie, which anyone holding APP_KEY can forge.
 */
class EnsureMcpOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('api');
        if (!$request->bearerToken() || !$user || $user->getKey() !== User::OWNER_ID || !$user->tokenCan('mcp:use')) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        return $next($request);
    }
}
