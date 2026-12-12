<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On GET /oauth/authorize: PKCE must use S256 (league/oauth2-server also accepts "plain"), and the consent screen is
 * always shown. Without prompt=consent, Passport approves silently while the owner holds a valid token for the
 * client, so a link with someone else's state and code_challenge would get a code issued without a click.
 */
class McpAuthorizeRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->query('code_challenge_method') !== 'S256') {
            return response()->json(['error' => 'invalid_request', 'error_description' => 'PKCE with code_challenge_method=S256 is required'], 400);
        }
        $request->query->set('prompt', 'consent');

        return $next($request);
    }
}
