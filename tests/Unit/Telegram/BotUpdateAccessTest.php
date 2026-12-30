<?php

namespace Tests\Unit\Telegram;

use App\Http\Controllers\NewsController;
use App\Providers\AppServiceProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Longman\TelegramBot\Entities\Message;
use Longman\TelegramBot\Entities\Update;
use Longman\TelegramBot\Request;
use Longman\TelegramBot\Telegram;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpTelegramBot\Laravel\Telegram\Commands\CallbackqueryCommand;
use PhpTelegramBot\Laravel\Telegram\Commands\GenericmessageCommand;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * Who may run the bot's commands and press its buttons.
 *
 * Strategy: the real library object, built as the package's service provider builds it, but with no
 * bot database and with an HTTP client that records the calls to Telegram. All updates of a test go
 * through this one object, as they do in telegram:custom-fetch.
 */
class BotUpdateAccessTest extends TestCase
{
    private const ADMIN = 111;
    private const OTHER = 999;

    private Telegram $bot;

    private int $updateId = 100;

    /** Calls to Telegram since the last update: [method, parameters]. */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->bot = new Telegram('1:test', 'TestBot');
        $this->bot->addCommandClass(CallbackqueryCommand::class);
        $this->bot->addCommandClass(GenericmessageCommand::class);
        $this->bot->enableAdmins([self::ADMIN]);

        Request::setClient(new Client([
            'base_uri' => 'https://api.telegram.org',
            'handler' => function (RequestInterface $request) {
                parse_str((string) $request->getBody(), $parameters);
                $this->calls[] = [basename($request->getUri()->getPath()), $parameters];

                return Create::promiseFor(new Response(200, [], '{"ok":true,"result":true}'));
            },
        ]));

        $this->app->instance(Telegram::class, $this->bot);
        (new AppServiceProvider($this->app))->boot();
    }

    protected function tearDown(): void
    {
        // The client is static: leave the library's own one for other tests.
        Request::setClient(new Client(['base_uri' => 'https://api.telegram.org']));
        parent::tearDown();
    }

    public static function libraryAdminCommands(): array
    {
        return [['chats'], ['cleanup'], ['debug'], ['sendtoall'], ['sendtochannel'], ['whois']];
    }

    #[DataProvider('libraryAdminCommands')]
    public function test_library_admin_commands_stay_with_the_admin(string $command): void
    {
        $this->message(self::ADMIN, 'hello');
        $this->assertNotNull($this->bot->getCommandObject($command), 'the admin has the command');

        $this->message(self::OTHER, 'hello');
        $this->assertNull($this->bot->getCommandObject($command), 'the next sender does not');

        $this->message(self::ADMIN, 'hello');
        $this->assertNotNull($this->bot->getCommandObject($command), 'the admin has it again');
    }

    public function test_a_command_answers_only_the_admin(): void
    {
        $this->message(self::ADMIN, '/debug');
        $this->assertSame(['sendMessage'], array_column($this->calls, 0));
        $this->assertEquals(self::ADMIN, $this->calls[0][1]['chat_id']);

        $this->message(self::OTHER, '/debug');
        $this->assertSame([], $this->calls);
    }

    public function test_channel_posts_after_an_admin_update_still_pass(): void
    {
        $this->message(self::ADMIN, 'hello');

        $response = $this->process(['channel_post' => [
            'message_id' => 5, 'date' => 1, 'chat' => ['id' => -1001, 'type' => 'channel', 'title' => 'Channel'], 'text' => 'post',
        ]]);

        // An update the filter refuses comes back as "denied".
        $this->assertTrue($response->isOk());
        $this->assertSame($this->updateId, $this->bot->getLastUpdateId());
    }

    public function test_the_admins_button_press_reaches_the_controller(): void
    {
        $this->newsItem(7);
        $controller = Mockery::mock(NewsController::class);
        $controller->shouldReceive('approve')->once()
            ->withArgs(fn ($news, $message) => $news->id === 7 && $message instanceof Message);
        $this->app->instance(NewsController::class, $controller);

        $this->press(self::ADMIN, 'news_approve 7');

        $this->assertSame(['answerCallbackQuery'], array_column($this->calls, 0));
        $this->assertStringContainsString('news_approve', $this->calls[0][1]['text']);
    }

    public function test_the_admins_delete_button_works(): void
    {
        $this->press(self::ADMIN, 'delete');

        $this->assertSame(['deleteMessage', 'answerCallbackQuery'], array_column($this->calls, 0));
        $this->assertSame('Ok!', $this->calls[1][1]['text']);
    }

    #[DataProvider('buttons')]
    public function test_a_press_by_anyone_else_changes_nothing(string $data): void
    {
        $this->newsItem(7);
        $controller = Mockery::mock(NewsController::class);
        $controller->shouldNotReceive('approve');
        $this->app->instance(NewsController::class, $controller);

        $this->message(self::ADMIN, 'hello');
        $this->press(self::OTHER, $data);

        $this->assertSame(['answerCallbackQuery'], array_column($this->calls, 0));
        $this->assertArrayNotHasKey('text', $this->calls[0][1]);
    }

    public static function buttons(): array
    {
        return [['news_approve 7'], ['news_approve 8'], ['delete'], ['other_action 1']];
    }

    private function message(int $from, string $text): void
    {
        $message = ['message_id' => $this->updateId, 'date' => 1, 'from' => $this->user($from), 'chat' => $this->chat($from), 'text' => $text];
        if (str_starts_with($text, '/')) {
            $message['entities'] = [['type' => 'bot_command', 'offset' => 0, 'length' => strlen($text)]];
        }

        $this->process(['message' => $message]);
    }

    private function press(int $from, string $data): void
    {
        $this->process(['callback_query' => [
            'id' => '1', 'from' => $this->user($from), 'chat_instance' => '1', 'data' => $data,
            'message' => ['message_id' => 50, 'date' => 1, 'chat' => $this->chat($from), 'text' => 'review'],
        ]]);
    }

    private function process(array $update)
    {
        $this->calls = [];

        return $this->bot->processUpdate(new Update(['update_id' => ++$this->updateId] + $update, 'TestBot'));
    }

    private function user(int $id): array
    {
        return ['id' => $id, 'is_bot' => false, 'first_name' => "User $id"];
    }

    private function chat(int $id): array
    {
        return ['id' => $id, 'type' => 'private', 'first_name' => "User $id"];
    }

    private function newsItem(int $id): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('news', function (Blueprint $t) {
            $t->id();
            $t->integer('status');
        });
        DB::table('news')->insert(['id' => $id, 'status' => 3]);
    }
}
