<?php

use App\Http\Controllers\McpOAuthController;
use App\Http\Middleware\EnsureMcpOwner;
use App\Http\Middleware\McpAuthorizeRequest;
use App\Mcp\Servers\BigCatsServer;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;
use Laravel\Mcp\Facades\Mcp;

// Remote MCP server for Claude's custom connector: OAuth 2.1 (Passport, PKCE) + owner-only tools.
Route::get('/.well-known/oauth-protected-resource/{path?}', [McpOAuthController::class, 'protectedResource'])
    ->where('path', 'mcp')->name('mcp.oauth.protected-resource');
Route::get('/.well-known/oauth-authorization-server/{path?}', [McpOAuthController::class, 'authorizationServer'])
    ->where('path', 'mcp')->name('mcp.oauth.authorization-server');
Route::post('/oauth/register', [McpOAuthController::class, 'register'])->middleware('throttle:10,1');

// Passport::ignoreRoutes() is set, so only the routes this flow needs exist (no client or token management API).
Route::prefix('oauth')->name('passport.')->group(function () {
    Route::post('/token', [AccessTokenController::class, 'issueToken'])->middleware('throttle')->name('token');
    Route::get('/authorize', [AuthorizationController::class, 'authorize'])
        ->middleware(['web', McpAuthorizeRequest::class])->name('authorizations.authorize');
    Route::middleware(['web', 'auth'])->group(function () {
        Route::post('/authorize', [ApproveAuthorizationController::class, 'approve'])->name('authorizations.approve');
        Route::delete('/authorize', [DenyAuthorizationController::class, 'deny'])->name('authorizations.deny');
    });
});

Mcp::web('/mcp', BigCatsServer::class)->middleware(['throttle:120,1', 'auth:api', EnsureMcpOwner::class]);
