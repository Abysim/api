<?php

namespace App\Providers;

use App\Services\News\FreeNewsService;
use App\Services\NewsCatcher3Service;
use App\Services\NewsServiceInterface;
use Illuminate\Support\ServiceProvider;
use Longman\TelegramBot\Entities\Update;
use Longman\TelegramBot\Telegram;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // NewsCatcherService (v2) is deprecated — kept for reference only.
        // Default driver is NewsCatcher3Service; set NEWS_DRIVER=free for FreeNewsService.
        $this->app->bind(NewsServiceInterface::class, function ($app) {
            return match (config('services.news.driver')) {
                'free' => $app->make(FreeNewsService::class),
                default => $app->make(NewsCatcher3Service::class),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->startEachBotUpdateWithFreshCommands();
    }

    /**
     * telegram:custom-fetch passes many updates through one Telegram object. Each update starts with
     * an empty command list, so the library picks the commands for that update's sender. The filter
     * lets every update through.
     */
    private function startEachBotUpdateWithFreshCommands(): void
    {
        // Without TELEGRAM_API_TOKEN (tests) there is no bot.
        if (! $this->app->bound(Telegram::class)) {
            return;
        }

        $this->app->make(Telegram::class)->setUpdateFilter(static function (Update $update, Telegram $bot): bool {
            (function (): void {
                $this->commands_objects = [];
            })->call($bot);

            return true;
        });
    }
}
