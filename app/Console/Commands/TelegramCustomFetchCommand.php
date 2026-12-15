<?php

namespace App\Console\Commands;

use Illuminate\Database\DetectsLostConnections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Longman\TelegramBot\Entities\Update;
use Longman\TelegramBot\Telegram;
use PhpTelegramBot\Laravel\Console\Commands\TelegramFetchCommand;
use Throwable;

class TelegramCustomFetchCommand extends TelegramFetchCommand
{
    use DetectsLostConnections;

    /** Longest pause between two failed polls, in seconds. */
    public const MAX_BACKOFF = 10;

    protected $signature = 'telegram:custom-fetch
                            {--a|all-update-types : Explicitly allow all updates (including "chat_member")}
                            {--timeout= : Max execution time in seconds (default: 60)}
                            {--allowed-updates= : Define allowed updates (comma-seperated)}';

    public function getSubscribedSignals(): array
    {
        return [];
    }

    public function handle(Telegram $bot)
    {
        $startTime = $this->now();
        $timeout = $this->option('timeout') ?: 60;

        $this->callSilent('telegram:delete-webhook');

        $options = [
            'timeout' => 10
        ];

        if ($this->option('all-update-types')) {
            $options['allowed_updates'] = Update::getUpdateTypes();
        } elseif ($allowedUpdates = $this->option('allowed-updates')) {
            $options['allowed_updates'] = Str::of($allowedUpdates)->explode(',');
        }

        // A poll that throws comes back at once, so without a pause the loop spins
        // and logs the same error tens of thousands of times a second until the
        // timeout (seen when MySQL drops the bot's connection at night).
        $failures = 0;

        while ($this->now() - $startTime < $timeout) {
            try {
                $response = $bot->handleGetUpdates($options);
            } catch (Throwable $e) {
                $failures++;

                // Report the first failure of a streak only; the rest are the same error.
                if ($failures === 1) {
                    report($e);
                }

                if ($this->causedByLostConnection($e)) {
                    $this->reconnect($bot);
                }

                $remaining = $timeout - ($this->now() - $startTime);
                $this->pause(min(2 ** ($failures - 1), self::MAX_BACKOFF, max($remaining, 0)));

                continue;
            }

            if ($failures > 0) {
                Log::info("telegram:custom-fetch recovered after {$failures} failed polls");
                $failures = 0;
            }

            if (! $response->isOk()) {
                $this->error($response->getDescription());
                // A refused poll also returns at once (no network, no DB handle).
                $this->pause(1);
            }
        }

        if ($failures > 1) {
            Log::warning("telegram:custom-fetch stopped with {$failures} failed polls in a row");
        }
    }

    /**
     * Gives the bot a fresh PDO: the Longman DB layer keeps the old, dead handle
     * that the service provider passed in at boot.
     */
    protected function reconnect(Telegram $bot): void
    {
        try {
            $bot->enableExternalMySql(DB::reconnect('mysql')->getPdo(), 'bot_');
        } catch (Throwable $e) {
            // The server is still away: the next poll fails and backs off again.
        }
    }

    protected function pause(int $seconds): void
    {
        if ($seconds > 0) {
            sleep($seconds);
        }
    }

    protected function now(): int
    {
        return time();
    }
}
