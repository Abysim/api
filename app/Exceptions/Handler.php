<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Request;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * Rejected OAuth tokens and requests (bad bearer, bad grant) are client errors, not app errors to log.
     */
    protected $dontReport = [
        \League\OAuth2\Server\Exception\OAuthServerException::class,
        \Laravel\Passport\Exceptions\OAuthServerException::class,
    ];

    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        // MCP clients must get the 401 (with laravel/mcp's WWW-Authenticate header) whatever their Accept header;
        // the default would redirect a non-JSON request to the login page.
        $this->renderable(function (AuthenticationException $e, Request $request) {
            if ($request->is('mcp')) {
                return response()->json(['message' => $e->getMessage()], 401);
            }
        });
    }
}
