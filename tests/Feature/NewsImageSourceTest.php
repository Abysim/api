<?php

namespace Tests\Feature;

use App\Helpers\FileHelper;
use App\Http\Controllers\NewsController;
use App\Mcp\Secrets;
use App\Models\News;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Longman\TelegramBot\Entities\Update;
use Longman\TelegramBot\Request;
use Longman\TelegramBot\Telegram;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpTelegramBot\Laravel\Telegram\Commands\GenericmessageCommand;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * Where a news image comes from and what is kept of it: raster images only, and a photo that Telegram holds becomes
 * our own file, because Telegram's address for it holds the bot's token.
 *
 * Strategy: an in-memory SQLite table, a temporary storage folder, the real bot library with an HTTP client that
 * records the calls to Telegram and answers as Telegram does.
 */
class NewsImageSourceTest extends TestCase
{
    private const ADMIN = 42;

    private const TOKEN = '123456:ABCdefGHIjklMNOpqrSTUvwxYZ0123456789';

    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

    private string $storage;

    /** Calls to Telegram: [method, parameters]. */
    private array $calls = [];

    /** Whether Telegram takes a photo and gives the bot's files. */
    private bool $telegramOk = true;

    private string $logged = '';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'telegram.admins' => (string) self::ADMIN,
            'telegram.bot.api_token' => self::TOKEN,
            'services.ifttt.webhook_key' => 'ifttt-secret-key-0123456789',
            'scraper.url' => 'https://scraper.example.com/',
            'scraper.key' => null,
            'scraper.vps_url' => null,
            'scraper.vps_key' => null,
        ]);
        Secrets::forget();
        DB::purge('sqlite');
        Schema::create('news', function (Blueprint $t) {
            $t->id();
            $t->integer('status')->default(3);
            $t->timestamps();
            $t->date('date')->nullable();
            foreach (['platform', 'external_id', 'author', 'language', 'title', 'content', 'publish_title', 'publish_content', 'publish_tags',
                'media', 'filename', 'source', 'link', 'analysis', 'previous_analysis', 'content_hashes', 'published_url', 'original_title', 'original_content'] as $c) {
                $t->text($c)->nullable();
            }
            foreach (['is_content_cleaned', 'is_translated', 'is_auto', 'is_deep', 'is_deepest'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->integer('analysis_count')->default(0);
            $t->integer('message_id')->nullable();
            $t->timestamp('posted_at')->nullable();
            $t->timestamp('published_at')->nullable();
        });
        DB::table('news')->insert([
            'id' => 1, 'status' => 3, 'date' => '2026-12-30', 'platform' => 'FreeNews', 'language' => 'uk', 'message_id' => 50,
            'title' => 'Леви', 'content' => 'Текст.', 'publish_title' => 'Леви', 'publish_content' => 'Текст.', 'publish_tags' => '#лев',
            'media' => 'https://cdn.example.com/lion.jpg', 'source' => 'Example', 'link' => 'https://news.example.com/lions',
        ]);

        $this->storage = sys_get_temp_dir() . '/news-image-test-' . getmypid() . '-' . uniqid();
        mkdir($this->storage . '/app/public/news', 0777, true);
        $this->app->useStoragePath($this->storage);

        $bot = new Telegram(self::TOKEN, 'TestBot');
        $bot->addCommandClass(GenericmessageCommand::class);
        $bot->enableAdmins([self::ADMIN]);
        $this->app->instance(Telegram::class, $bot);
        Request::setClient(new Client([
            'base_uri' => 'https://api.telegram.org',
            'handler' => fn (RequestInterface $request) => Create::promiseFor(new Response(200, [], json_encode($this->telegram($request)))),
        ]));

        Log::listen(function ($event) {
            $this->logged .= $event->message . json_encode($event->context) . "\n";
        });
    }

    protected function tearDown(): void
    {
        Request::setClient(new Client(['base_uri' => 'https://api.telegram.org']));
        Secrets::forget();
        exec('rm -rf ' . escapeshellarg($this->storage));
        parent::tearDown();
    }

    private function telegram(RequestInterface $request): array
    {
        $method = basename($request->getUri()->getPath());
        parse_str((string) $request->getBody(), $parameters);
        $this->calls[] = [$method, $parameters];

        if (!$this->telegramOk) {
            return ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: file is temporarily unavailable'];
        }

        return ['ok' => true, 'result' => match ($method) {
            'getFile' => ['file_id' => $parameters['file_id'], 'file_path' => "photos/$parameters[file_id].jpg"],
            'editMessageMedia', 'sendPhoto', 'sendMessage' => ['message_id' => 60, 'date' => 1, 'chat' => ['id' => self::ADMIN, 'type' => 'private']]
                + ($method === 'sendMessage' ? ['text' => $parameters['text']] : $this->photo()),
            default => true,
        }];
    }

    /** The sizes in a message, the largest one in the middle. */
    private function photo(): array
    {
        return ['photo' => array_map(
            fn (string $id, int $size) => ['file_id' => $id, 'file_unique_id' => $id, 'width' => 10, 'height' => 10, 'file_size' => $size],
            ['small', 'large', 'medium'],
            [10, 300, 100]
        )];
    }

    private static function image(string $type): string
    {
        $image = imagecreatetruecolor(12, 8);
        ob_start();
        ('image' . $type)($image);

        return ob_get_clean();
    }

    /** The bot gets a photo as an answer to its "image" question about item 1. */
    private function sendPhotoToBot(string $caption, int $messageId = 70): void
    {
        $this->calls = [];
        $this->app->make(Telegram::class)->processUpdate(new Update(['update_id' => $messageId, 'message' => [
            'message_id' => $messageId, 'date' => 1, 'caption' => $caption,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Admin'],
            'chat' => ['id' => self::ADMIN, 'type' => 'private', 'first_name' => 'Admin'],
        ] + $this->photo()], 'TestBot'));
    }

    private function assertOwnUpload(News $news, string $contents): void
    {
        $this->assertMatchesRegularExpression('#/storage/news/uploads/1-[0-9a-f]{32}\.jpg$#', (string) $news->media);
        $this->assertSame($contents, file_get_contents((string) $news->uploadedMediaPath()));
    }

    /** The token is in no field of the item, no log line and nothing sent to the chat. */
    private function assertTokenStaysInside(): void
    {
        $this->assertStringNotContainsString('ABCdef', json_encode(DB::table('news')->get()));
        $this->assertStringNotContainsString('ABCdef', $this->logged);
        $this->assertStringNotContainsString('ABCdef', json_encode($this->calls));
    }

    public function test_a_photo_sent_to_the_bot_is_kept_as_our_own_file(): void
    {
        $jpeg = self::image('jpeg');
        Http::fake(['https://api.telegram.org/file/bot' . self::TOKEN . '/photos/large.jpg' => Http::response($jpeg)]);
        Http::preventStrayRequests();

        $this->sendPhotoToBot('@TestBot news_image 1');

        $news = News::find(1);
        $this->assertOwnUpload($news, $jpeg);
        // The observer copied it into the working file and showed it in the review message by our own address.
        $this->assertMatchesRegularExpression('/^1[0-9a-f]{32}\.jpeg$/', (string) $news->filename);
        $edit = collect($this->calls)->firstWhere(0, 'editMessageMedia');
        $this->assertSame($news->media, json_decode($edit[1]['media'], true)['media']);
        $this->assertTokenStaysInside();
    }

    public function test_a_photo_the_bot_cannot_load_changes_nothing_and_says_so(): void
    {
        Http::fake(['*' => Http::response('', 404)]);

        $this->sendPhotoToBot('@TestBot news_image 1');

        $this->assertSame('https://cdn.example.com/lion.jpg', News::find(1)->media);
        $this->assertSame(['getFile', 'sendMessage'], array_column($this->calls, 0));
        $this->assertStringContainsString('News image not changed', $this->calls[1][1]['text']);
        $this->assertStringContainsString('Telegram photo not loaded', $this->logged);
        $this->assertTokenStaysInside();
    }

    public function test_when_only_telegram_can_load_an_image_its_copy_becomes_the_source(): void
    {
        $jpeg = self::image('jpeg');
        Http::fake([
            'https://api.telegram.org/file/*' => Http::response($jpeg),
            '*' => Http::response('', 403),
        ]);

        $news = News::find(1);
        $news->media = 'https://closed.example.com/tiger.jpg';
        $news->save();

        $news = News::find(1);
        $this->assertOwnUpload($news, $jpeg);
        $this->assertNotEmpty($news->filename);
        $this->assertTokenStaysInside();
    }

    public function test_when_telegram_does_not_give_its_copy_the_address_stays(): void
    {
        Http::fake(['*' => Http::response('', 403)]);

        $news = News::find(1);
        $news->media = 'https://closed.example.com/tiger.jpg';
        $news->save();

        $news = News::find(1);
        $this->assertSame('https://closed.example.com/tiger.jpg', $news->media);
        $this->assertEmpty($news->filename);
        // One edit of the message: saving nothing new must not start another round.
        $this->assertCount(1, collect($this->calls)->where(0, 'editMessageMedia'));
        $this->assertTokenStaysInside();
    }

    public function test_a_new_review_message_keeps_telegrams_copy_as_our_own_file(): void
    {
        $jpeg = self::image('jpeg');
        Http::fake([
            'https://api.telegram.org/file/*' => Http::response($jpeg),
            '*' => Http::response('', 403),
        ]);
        DB::table('news')->update(['message_id' => null, 'status' => 0]);

        $send = new \ReflectionMethod(NewsController::class, 'sendNewsToReview');
        $send->invoke((new \ReflectionClass(NewsController::class))->newInstanceWithoutConstructor(), News::find(1));

        $news = News::find(1);
        $this->assertSame(60, $news->message_id);
        $this->assertOwnUpload($news, $jpeg);
        $this->assertTokenStaysInside();
    }

    public function test_a_new_review_message_leaves_the_address_when_telegrams_copy_cannot_be_loaded(): void
    {
        Http::fake(['*' => Http::response('', 403)]);
        DB::table('news')->update(['message_id' => null, 'status' => 0]);

        $send = new \ReflectionMethod(NewsController::class, 'sendNewsToReview');
        $send->invoke((new \ReflectionClass(NewsController::class))->newInstanceWithoutConstructor(), News::find(1));

        $news = News::find(1);
        $this->assertSame(60, $news->message_id);
        $this->assertSame('https://cdn.example.com/lion.jpg', $news->media);
        $this->assertTokenStaysInside();
    }

    public function test_an_unreachable_telegram_leaves_no_token_in_the_notes_log_line(): void
    {
        Request::setClient(new Client(['base_uri' => 'https://api.telegram.org', 'handler' => function (RequestInterface $request) {
            throw new \GuzzleHttp\Exception\ConnectException('cURL error 28 for ' . $request->getUri(), $request);
        }]));

        (new \App\Mcp\McpNotifier())->item('news_action', '#1 approve: ok', 50);

        $this->assertStringContainsString('MCP note not sent', $this->logged);
        $this->assertStringContainsString('cURL error 28', $this->logged);
        $this->assertTokenStaysInside();
    }

    public function test_the_retrigger_command_sends_our_own_address(): void
    {
        DB::table('news')->update([
            'media' => 'https://api.telegram.org/file/bot' . self::TOKEN . '/photos/p.jpg', 'filename' => '1abc.jpeg',
            'status' => 6, 'published_at' => now(), 'published_url' => 'https://bigcats.example/1',
        ]);
        $sent = [];
        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$sent) {
            $sent[] = $request->data();

            return Http::response('ok');
        });

        $this->artisan('news:retrigger-ifttt', ['--since' => '2026-01-01', '--delay' => 0])->assertSuccessful()->run();

        $this->assertCount(1, $sent);
        $this->assertStringEndsWith('/storage/news/1abc.jpeg', $sent[0]['value2']);
    }

    public function test_the_address_for_other_services_is_never_telegrams(): void
    {
        $news = News::find(1);
        $this->assertSame('https://cdn.example.com/lion.jpg', $news->getPublicImageUrl());

        // An address with a parameter of its own is the source's, and stays.
        $news->media = 'https://cdn.example.com/lion.jpg?token=abc';
        $this->assertSame($news->media, $news->getPublicImageUrl());

        $news->media = 'https://api.telegram.org/file/bot' . self::TOKEN . '/photos/p.jpg';
        $this->assertNull($news->getPublicImageUrl());

        $news->filename = '1abc.jpeg';
        $this->assertSame($news->getFileUrl(), $news->getPublicImageUrl());
        $this->assertStringEndsWith('/storage/news/1abc.jpeg', $news->getPublicImageUrl());
    }

    public static function telegramAddresses(): array
    {
        return [
            ['https://api.telegram.org/file/bot' . self::TOKEN . '/photos/p.jpg', true],
            [' HTTPS://API.telegram.org/file/bot1:a/photos/p.jpg', true],
            ['api.telegram.org/file/bot1:a/photos/p.jpg', true],
            ['https://cdn.example.com/lion.jpg', false],
            ['https://t.me/bigcats/1', false],
            ['', false],
            [null, false],
        ];
    }

    #[DataProvider('telegramAddresses')]
    public function test_telegrams_file_addresses_are_recognised(?string $url, bool $expected): void
    {
        $this->assertSame($expected, FileHelper::isTelegramFileUrl($url));
    }

    /** The hourly publishing step with one approved item. $answer gets each request and returns the response. */
    private function publish(\Closure $answer): void
    {
        $this->travelTo('2026-12-30 12:00:00');
        Schema::create('flickr_photos', function (Blueprint $t) {
            $t->id();
            $t->integer('status');
            $t->timestamp('published_at')->nullable();
        });
        Schema::create('bluesky_connections', function (Blueprint $t) {
            $t->id();
            $t->string('handle');
        });
        DB::table('news')->update(['status' => 5, 'is_content_cleaned' => true]);
        Http::fake($answer);

        $publish = new \ReflectionMethod(NewsController::class, 'publish');
        $publish->invoke((new \ReflectionClass(NewsController::class))->newInstanceWithoutConstructor());
    }

    public function test_an_old_item_with_telegrams_address_is_published_without_it(): void
    {
        DB::table('news')->update(['media' => 'https://api.telegram.org/file/bot' . self::TOKEN . '/photos/p.jpg']);
        $sent = [];

        $this->publish(function (\Illuminate\Http\Client\Request $request) use (&$sent) {
            if (str_starts_with($request->url(), 'https://maker.ifttt.com/')) {
                $sent[] = $request->data();

                return Http::response('ok');
            }

            return Http::response('', 404);
        });

        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Леви', $sent[0]['value1']);
        $this->assertNull($sent[0]['value2']);
        $this->assertSame(6, DB::table('news')->value('status'));
    }

    public function test_a_failed_publish_is_reported_without_the_webhook_key(): void
    {
        $this->publish(function (\Illuminate\Http\Client\Request $request) {
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 28 for ' . $request->url());
        });

        $note = collect($this->calls)->first(fn (array $call) => str_contains($call[1]['text'] ?? '', 'News not published! '));
        $this->assertStringContainsString('cURL error 28 for https://maker.ifttt.com/', $note[1]['text']);
        $this->assertStringContainsString('News publish failed', $this->logged);
        $this->assertStringNotContainsString('ifttt-secret-key', $this->logged . json_encode($this->calls));
        $this->assertSame(5, DB::table('news')->value('status'));
    }

    public static function images(): array
    {
        return ['jpeg' => ['jpeg'], 'png' => ['png'], 'gif' => ['gif'], 'webp' => ['webp']];
    }

    #[DataProvider('images')]
    public function test_a_raster_image_is_saved_under_its_own_type(string $type): void
    {
        // Named and announced as something else: only the content counts.
        Http::fake(['*' => Http::response(self::image($type), 200, ['Content-Type' => 'image/svg+xml'])]);

        News::find(1)->loadMediaFile();

        $name = (string) News::find(1)->filename;
        $this->assertMatchesRegularExpression('/^1[0-9a-f]{32}\.' . $type . '$/', $name);
        $this->assertFileExists($this->storage . '/app/public/news/' . $name);
    }

    public function test_an_avif_image_is_saved_too(): void
    {
        // The start of a file is what its type is read from; this PHP can't draw one.
        $avif = "\0\0\0\x20ftypavif\0\0\0\0avifmif1miafMA1B" . str_repeat("\0", 64);
        Http::fake(['*' => Http::response($avif)]);

        News::find(1)->loadMediaFile();

        $this->assertMatchesRegularExpression('/^1[0-9a-f]{32}\.avif$/', (string) News::find(1)->filename);
    }

    public static function otherFiles(): array
    {
        return [
            'svg' => [self::SVG],
            'svg with an xml line' => ['<?xml version="1.0"?>' . "\n" . self::SVG],
            'html' => ['<!DOCTYPE html><html><script>alert(1)</script></html>'],
            'bmp' => ['BM' . pack('V', 58) . str_repeat("\0", 4) . pack('V', 54) . pack('VVVvvVVVVVV', 40, 1, 1, 1, 24, 0, 4, 0, 0, 0, 0) . "\0\0\0\0"],
        ];
    }

    #[DataProvider('otherFiles')]
    public function test_any_other_file_is_not_saved(string $contents): void
    {
        Http::fake(['*' => Http::response($contents, 200, ['Content-Type' => 'image/jpeg'])]);

        News::find(1)->loadMediaFile();
        $this->assertEmpty(News::find(1)->filename);

        DB::table('news')->update(['status' => 4, 'message_id' => null]);
        try {
            (new \ReflectionClass(NewsController::class))->newInstanceWithoutConstructor()->restore(News::find(1));
        } catch (\Throwable) {
        }
        $this->assertEmpty(News::find(1)->filename);

        $this->assertNull(News::storeUpload(1, $contents));
        $this->assertSame([], glob($this->storage . '/app/public/news/*'));
    }
}
