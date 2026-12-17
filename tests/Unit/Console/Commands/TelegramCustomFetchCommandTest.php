<?php

namespace Tests\Unit\Console\Commands;

use App\Console\Commands\TelegramCustomFetchCommand;
use ErrorException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Support\Facades\Log;
use Longman\TelegramBot\Entities\ServerResponse;
use Longman\TelegramBot\Exception\TelegramException;
use Longman\TelegramBot\Telegram;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Tests for the getUpdates loop of telegram:custom-fetch.
 *
 * Strategy: a fake clock (now/pause) and a mocked Telegram whose handleGetUpdates()
 * plays a script of steps. Each step sets the bot's last update id (what processUpdate()
 * or the DB read would leave behind) and then returns a response or throws.
 * When the script runs out, every poll succeeds and takes the whole poll timeout.
 */
class TelegramCustomFetchCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    public static function lostConnectionWarnings(): array
    {
        return [
            'gone away on execute' => ['PDOStatement::execute(): MySQL server has gone away'],
            'gone away on prepare' => ['PDO::prepare(): MySQL server has gone away'],
            'send error' => ['PDOStatement::execute(): Error while sending QUERY packet. PID=12345'],
            'packets out of order' => ['PDO::prepare(): Packets out of order. Expected 1 received 0. Packet size=145'],
        ];
    }

    #[DataProvider('lostConnectionWarnings')]
    public function test_reconnects_on_lost_connection_warning(string $message): void
    {
        $command = $this->run_with([
            $this->fail_with(new ErrorException($message, 0, E_WARNING)),
        ]);

        $this->assertSame(1, $command->reconnects);
        $this->assertSame([1], $command->pauses);
    }

    public function test_still_reconnects_on_wrapped_sqlstate_error(): void
    {
        $command = $this->run_with([
            $this->fail_with(new TelegramException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away')),
        ]);

        $this->assertSame(1, $command->reconnects);
    }

    public function test_network_errors_do_not_reconnect(): void
    {
        $command = $this->run_with([
            $this->fail_with(new ConnectException(
                'cURL error 56: Recv failure: Connection reset by peer',
                new PsrRequest('POST', 'https://api.telegram.org/bot/getUpdates')
            )),
            $this->fail_with(new ErrorException('fwrite(): Send of 12 bytes failed with errno=104 Connection reset by peer', 0, E_WARNING)),
            $this->fail_with(new ErrorException('file_get_contents(): Error while sending request', 0, E_WARNING)),
        ]);

        $this->assertSame(0, $command->reconnects);
        $this->assertSame([1, 2, 4], $command->pauses);
    }

    public function test_poll_failures_back_off(): void
    {
        $failures = array_fill(0, 6, $this->fail_with(new TelegramException('Telegram returned an invalid response!')));

        $command = $this->run_with($failures);

        $this->assertSame([1, 2, 4, 8, 10, 10], $command->pauses);
    }

    public function test_refused_poll_backs_off(): void
    {
        $command = $this->run_with([
            $this->respond(['ok' => false, 'description' => 'Bad Gateway']),
            $this->respond(['ok' => false, 'description' => 'Bad Gateway']),
            $this->respond(['ok' => false, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 5]]),
        ]);

        $this->assertSame([1, 2, 5], $command->pauses);
    }

    public function test_handler_errors_on_new_updates_retry_at_once(): void
    {
        $command = $this->run_with([
            $this->respond(['ok' => true], 100),
            $this->fail_with(new RuntimeException('handler failed'), 101),
            $this->fail_with(new RuntimeException('handler failed'), 102),
            $this->fail_with(new RuntimeException('another handler failed'), 103),
            $this->respond(['ok' => true], 104),
        ]);

        $this->assertSame([], $command->pauses);
        // The poll after each failed handler ran straight away, without waiting.
        $this->assertSame([0, 0, 0, 0, 0], array_slice($command->pollTimes, 0, 5));
    }

    public function test_handler_errors_do_not_grow_the_backoff(): void
    {
        $network = new ConnectException('cURL error 28: timed out', new PsrRequest('POST', 'https://api.telegram.org'));

        $command = $this->run_with([
            $this->respond(['ok' => true], 100),
            $this->fail_with($network, 100),
            $this->fail_with(new RuntimeException('handler failed'), 101),
            $this->fail_with(new RuntimeException('handler failed'), 102),
            $this->fail_with($network, 102),
        ]);

        $this->assertSame([1, 2], $command->pauses);
    }

    public function test_repeating_failure_without_progress_cannot_spin(): void
    {
        // The update's handler fails before it is stored, so Telegram sends it again and again.
        $command = $this->run_with([
            $this->respond(['ok' => true], 100),
            ...array_fill(0, 200, $this->fail_with(new RuntimeException('handler failed'), 101)),
        ]);

        // Only the first time it reached update 101 was retried at once; the last pause
        // is cut to what is left of the run.
        $this->assertSame([1, 2, 4, 8, 10, 10, 10, 10, 3], $command->pauses);
        $this->assertCount(11, $command->pollTimes);
    }

    public function test_handler_error_on_first_poll_is_not_retried_at_once(): void
    {
        // With nothing to compare the update id against, the first failure backs off.
        $command = $this->run_with([
            $this->fail_with(new RuntimeException('handler failed'), 101),
        ]);

        $this->assertSame([1], $command->pauses);
    }

    /** A step that leaves the bot at $updateId and returns a response with $data. */
    private function respond(array $data, ?int $updateId = null): array
    {
        return [$updateId, new ServerResponse($data, 'bot')];
    }

    /** A step that leaves the bot at $updateId and throws $e. */
    private function fail_with(\Throwable $e, ?int $updateId = null): array
    {
        return [$updateId, $e];
    }

    private function run_with(array $steps, int $timeout = 60): TestableTelegramCustomFetchCommand
    {
        $command = new TestableTelegramCustomFetchCommand();
        $command->setLaravel($this->app);
        $command->testOptions = ['timeout' => $timeout];

        $lastUpdateId = null;
        $bot = Mockery::mock(Telegram::class);
        $bot->shouldReceive('getLastUpdateId')->andReturnUsing(function () use (&$lastUpdateId) {
            return $lastUpdateId;
        });
        $bot->shouldReceive('handleGetUpdates')->andReturnUsing(
            function (array $options) use (&$steps, &$lastUpdateId, $command) {
                $command->pollTimes[] = $command->clock;

                if (! $steps) {
                    $command->clock += $options['timeout'];

                    return new ServerResponse(['ok' => true], 'bot');
                }

                [$updateId, $outcome] = array_shift($steps);
                $lastUpdateId = $updateId ?? $lastUpdateId;

                if ($outcome instanceof \Throwable) {
                    throw $outcome;
                }

                return $outcome;
            }
        );

        $command->handle($bot);

        return $command;
    }
}

/**
 * Testable subclass with a fake clock and no artisan, DB or real sleeping.
 */
class TestableTelegramCustomFetchCommand extends TelegramCustomFetchCommand
{
    /** Polls after this many are cut off by the clock, so a spinning loop still ends. */
    public const MAX_POLLS = 500;

    public array $testOptions = [];
    public array $pauses = [];
    public array $pollTimes = [];
    public int $clock = 0;
    public int $reconnects = 0;

    public function option($key = null)
    {
        if ($key === null) {
            return $this->testOptions;
        }

        return $this->testOptions[$key] ?? null;
    }

    public function callSilent($command, array $arguments = [])
    {
        return 0;
    }

    public function error($string, $verbosity = null)
    {
    }

    protected function reconnect(Telegram $bot): void
    {
        $this->reconnects++;
    }

    protected function pause(int $seconds): void
    {
        $this->pauses[] = $seconds;
        $this->clock += $seconds;
    }

    protected function now(): int
    {
        return count($this->pollTimes) >= self::MAX_POLLS ? PHP_INT_MAX : $this->clock;
    }
}
