<?php

namespace App\Console\Commands;

use ErrorException;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Longman\TelegramBot\Entities\ServerResponse;
use Longman\TelegramBot\Entities\Update;
use Longman\TelegramBot\Telegram;
use PDOException;
use PhpTelegramBot\Laravel\Console\Commands\TelegramFetchCommand;
use Throwable;

class TelegramCustomFetchCommand extends TelegramFetchCommand
{
    use DetectsLostConnections;

    /** Longest pause between two failed polls, in seconds. */
    public const MAX_BACKOFF = 10;

    /** Longest time Telegram may hold one getUpdates poll open, in seconds. */
    public const POLL_TIMEOUT = 10;

    /**
     * Seconds kept free at the end of the run, so the last poll is over before the
     * scheduler starts the next run a minute later (two polls at once get 409 Conflict).
     */
    public const END_MARGIN = 2;

    protected $signature = 'telegram:custom-fetch
                            {--a|all-update-types : Explicitly allow all updates (including "chat_member")}
                            {--timeout= : Max execution time in seconds (default: 60)}
                            {--allowed-updates= : Define allowed updates (comma-seperated)}';

    /** Failed polls in a row (thrown or refused). */
    private int $failures = 0;

    /** What was already logged in the current streak, so a repeat is not logged again. */
    private array $loggedInStreak = [];

    /** Highest update id the bot has got to in this run, null before the first poll. */
    private ?int $lastUpdateId = null;

    public function getSubscribedSignals(): array
    {
        return [];
    }

    public function handle(Telegram $bot)
    {
        $startTime = $this->now();
        $timeout = $this->option('timeout') ?: 60;

        $this->callSilent('telegram:delete-webhook');

        $options = [];

        if ($this->option('all-update-types')) {
            $options['allowed_updates'] = Update::getUpdateTypes();
        } elseif ($allowedUpdates = $this->option('allowed-updates')) {
            $options['allowed_updates'] = Str::of($allowedUpdates)->explode(',');
        }

        while (($remaining = $timeout - ($this->now() - $startTime)) > self::END_MARGIN) {
            $options['timeout'] = min(self::POLL_TIMEOUT, $remaining - self::END_MARGIN);

            // A poll that fails comes back at once, so without a pause the loop spins
            // and logs the same error tens of thousands of times a second until the
            // timeout (seen when MySQL drops the bot's connection at night).
            try {
                $response = $bot->handleGetUpdates($options);
            } catch (Throwable $e) {
                $reachedNewUpdate = $this->reachedNewUpdate($bot);

                if ($this->firstTimeInStreak(get_class($e) . ': ' . $e->getMessage())) {
                    report($e);
                }

                if ($this->isLostDatabaseConnection($e)) {
                    $this->reconnect($bot);
                }

                // handleGetUpdates() also runs the handlers, and one that throws stops the
                // batch. The update is recorded before its handler runs, so the next poll
                // starts after it: retry at once rather than hold up the updates behind it
                // (an album waits only 16 s for updates that come later). Only a new update id earns
                // this, so a failure that repeats without progress still backs off.
                if ($reachedNewUpdate) {
                    continue;
                }

                $this->failures++;
                $this->backOff($timeout - ($this->now() - $startTime));

                continue;
            }

            $this->reachedNewUpdate($bot);

            if (! $response->isOk()) {
                $this->failures++;
                $description = (string) $response->getDescription();
                $this->error($description);

                if ($this->firstTimeInStreak('refused: ' . $description)) {
                    Log::warning("telegram:custom-fetch: getUpdates refused: {$description}");
                }

                $this->backOff($timeout - ($this->now() - $startTime), $this->retryAfter($response));

                continue;
            }

            if ($this->failures > 0) {
                Log::info("telegram:custom-fetch recovered after {$this->failures} failed polls");
                $this->failures = 0;
            }

            $this->loggedInStreak = [];
        }

        if ($this->failures > 1) {
            Log::warning("telegram:custom-fetch stopped with {$this->failures} failed polls in a row");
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
            // The server may still be away: the next poll fails and backs off again.
            if ($this->firstTimeInStreak('reconnect: ' . get_class($e) . ': ' . $e->getMessage())) {
                Log::warning('telegram:custom-fetch: MySQL reconnect failed: ' . $e->getMessage());
            }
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

    /**
     * Only a database error may drop the connection: Laravel's lost-connection phrases
     * also match network errors ("reset by peer"), and a failed call to Telegram must
     * not tear down a healthy MySQL handle. Longman wraps PDO errors in its own
     * exception but keeps the SQLSTATE message. mysqlnd may also raise a warning
     * ("PDOStatement::execute(): MySQL server has gone away") before PDO throws, and
     * Laravel turns it into an ErrorException that Longman's catch lets through.
     */
    private function isLostDatabaseConnection(Throwable $e): bool
    {
        $isDatabaseError = $e instanceof PDOException
            || str_contains($e->getMessage(), 'SQLSTATE')
            || ($e instanceof ErrorException && preg_match('/^PDO(Statement)?::\w+\(\): /', $e->getMessage()));

        return $isDatabaseError && $this->causedByLostConnection($e);
    }

    /**
     * True when the bot got to an update id it had not reached before in this run.
     * processUpdate() sets the id before it runs the handler; a failed poll leaves it
     * at the last one stored in the database or handled before. Before the first poll
     * there is nothing to compare with, so that one counts as no progress.
     */
    private function reachedNewUpdate(Telegram $bot): bool
    {
        $id = $bot->getLastUpdateId();
        $isNew = $id !== null && $this->lastUpdateId !== null && $id > $this->lastUpdateId;

        if ($id !== null && ($this->lastUpdateId === null || $id > $this->lastUpdateId)) {
            $this->lastUpdateId = $id;
        }

        return $isNew;
    }

    /** True the first time this text comes up in the current streak of failures. */
    private function firstTimeInStreak(string $text): bool
    {
        if (isset($this->loggedInStreak[$text])) {
            return false;
        }

        $this->loggedInStreak[$text] = true;

        return true;
    }

    /** Waits 1, 2, 4, 8, then 10 s (or Telegram's retry_after), never past the run's end. */
    private function backOff(int $remaining, ?int $retryAfter = null): void
    {
        $seconds = $retryAfter ?? min(2 ** ($this->failures - 1), self::MAX_BACKOFF);

        $this->pause(min($seconds, max($remaining - self::END_MARGIN, 0)));
    }

    private function retryAfter(ServerResponse $response): ?int
    {
        $parameters = $response->getProperty('parameters');
        $retryAfter = is_array($parameters) ? ($parameters['retry_after'] ?? null) : null;

        return is_numeric($retryAfter) ? (int) $retryAfter : null;
    }
}
