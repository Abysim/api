<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** After auth:api: only the owner's token with the mcp:use scope reaches the MCP server. */
class EnsureMcpOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('api');
        if (!$user || $user->getKey() !== User::OWNER_ID || !$user->tokenCan('mcp:use')) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        return $next($request);
    }
}
