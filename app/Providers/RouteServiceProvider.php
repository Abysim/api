<?php

namespace App\Providers;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        if (env('APP_ENV') === 'production') {
            URL::forceScheme('https');
        }

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        $this->routes(function () {
            Route::middleware('api')
                ->group(base_path('routes/api.php'));

            // The owner connects accounts here from the browser, signed in to /admin: the same login
            // checks as on the panel's own pages.
            $admin = ['panel:admin', 'web', Authenticate::class, AuthenticateSession::class];

            Route::middleware($admin)
                ->prefix('twitter')
                ->group(base_path('routes/twitter.php'));

            Route::middleware($admin)
                ->prefix('fediverse')
                ->group(base_path('routes/fediverse.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
