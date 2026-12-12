<?php

use App\Http\Controllers\McpOAuthController;
use App\Http\Middleware\EnsureMcpOwner;
use App\Mcp\Servers\BigCatsServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// Remote MCP server for Claude's custom connector: OAuth 2.1 (Passport, PKCE) + owner-only tools.
Route::get('/.well-known/oauth-protected-resource/{path?}', [McpOAuthController::class, 'protectedResource'])
    ->where('path', '.*')->name('mcp.oauth.protected-resource');
Route::get('/.well-known/oauth-authorization-server/{path?}', [McpOAuthController::class, 'authorizationServer'])
    ->where('path', '.*')->name('mcp.oauth.authorization-server');
Route::post('/oauth/register', [McpOAuthController::class, 'register'])->middleware('throttle:10,1');

Mcp::web('/mcp', BigCatsServer::class)->middleware(['auth:api', EnsureMcpOwner::class, 'throttle:120,1']);
