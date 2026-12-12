<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Laravel\Passport\ClientRepository;

/**
 * OAuth discovery and dynamic client registration for the MCP server, on Passport 12. laravel/mcp's own
 * oauthRoutes() needs Passport 13 (Laravel 11+), so these mirror its endpoints. The protected-resource route keeps
 * laravel/mcp's name, which its AddWwwAuthenticateHeader middleware looks up for the 401 header.
 */
class McpOAuthController extends Controller
{
    private const SCOPES = ['mcp:use'];

    /** RFC 9728 protected resource metadata. */
    public function protectedResource(?string $path = ''): JsonResponse
    {
        return response()->json([
            'resource' => url('/' . $path),
            'authorization_servers' => [url('/' . $path)],
            'scopes_supported' => self::SCOPES,
        ], 200, [], JSON_UNESCAPED_SLASHES);
    }

    /** RFC 8414 authorization server metadata. */
    public function authorizationServer(?string $path = ''): JsonResponse
    {
        return response()->json([
            'issuer' => url('/' . $path),
            'authorization_endpoint' => route('passport.authorizations.authorize'),
            'token_endpoint' => route('passport.token'),
            'registration_endpoint' => url('/oauth/register'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => self::SCOPES,
        ], 200, [], JSON_UNESCAPED_SLASHES);
    }

    /**
     * RFC 7591 dynamic client registration: creates a public (PKCE, no secret) authorization-code client. Every
     * redirect URI must be one of services.mcp.redirect_uris, compared as exact strings.
     */
    public function register(Request $request, ClientRepository $clients): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'redirect_uris' => 'required|array|min:1|max:5',
            'redirect_uris.*' => 'required|string|max:2000',
            'client_name' => 'nullable|string|max:255',
        ]);
        $validator->after(function ($validator) use ($request) {
            $allowed = config('services.mcp.redirect_uris', []);
            foreach ((array) $request->input('redirect_uris', []) as $i => $uri) {
                if (is_string($uri) && !in_array($uri, $allowed, true)) {
                    $validator->errors()->add("redirect_uris.$i", 'not a permitted redirect URI');
                    Log::warning('MCP client registration refused: ' . json_encode(['redirect_uri' => mb_substr($uri, 0, 300)], JSON_UNESCAPED_SLASHES));
                }
            }
        });
        if ($validator->fails()) {
            return response()->json([
                'error' => 'invalid_redirect_uri',
                'error_description' => $validator->errors()->first(),
            ], 400);
        }

        $uris = array_values(array_unique($request->input('redirect_uris')));
        $client = $clients->create(null, $request->input('client_name') ?: 'MCP client', implode(',', $uris), null, false, false, false);

        return response()->json([
            'client_id' => (string) $client->getKey(),
            'client_name' => $client->name,
            'redirect_uris' => $uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => implode(' ', self::SCOPES),
        ], 201, [], JSON_UNESCAPED_SLASHES);
    }
}
