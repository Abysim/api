<?php

namespace Tests\Unit\Social;

use App\Bluesky;
use App\Fediverse;
use App\Friendica;
use App\Helpers\TelegramVideo;
use App\Models\Post;
use App\Social;
use Exception;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What each network gets for a Telegram post with a video.
 */
class VideoPostTest extends TestCase
{
    private const PDS = 'https://oyster.example.host.bsky.network';

    private const BLOB = ['$type' => 'blob', 'ref' => ['$link' => 'bafyvideo'], 'mimeType' => 'video/mp4', 'size' => 9];

    private const LINK = 'https://t.me/lion/21';

    private string $storage;

    /** @var string[] every request as "METHOD address without the query" */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://api.example.com',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'friendica.url' => 'https://friendica.example/ifttt/lion',
            'friendica.key' => 'key',
        ]);
        url()->forceRootUrl('https://api.example.com');
        url()->forceScheme('https');
        DB::purge('sqlite');
        Schema::create('bluesky_connections', function (Blueprint $t) {
            $t->id();
            foreach (['did', 'handle', 'secret', 'password', 'jwt', 'refresh'] as $column) {
                $t->string($column)->nullable();
            }
            $t->timestamps();
        });
        Schema::create('fediverse_connections', function (Blueprint $t) {
            $t->id();
            foreach (['account_id', 'url', 'handle', 'client_id', 'client_secret', 'token', 'cat'] as $column) {
                $t->string($column)->nullable();
            }
            $t->timestamps();
        });
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            foreach (['connection', 'connection_id', 'post_id', 'parent_post_id', 'root_post_id'] as $column) {
                $t->string($column);
            }
            $t->timestamps();
        });
        Schema::create('post_forwards', function (Blueprint $t) {
            $t->integer('from_id');
            $t->integer('to_id');
            $t->timestamps();
        });
        DB::table('bluesky_connections')->insert(['id' => 2, 'did' => 'did:plc:lion', 'handle' => 'lion.example', 'jwt' => 'jwt']);
        DB::table('fediverse_connections')->insert(['id' => 1, 'url' => 'https://social.example/', 'token' => 'token', 'cat' => '']);

        $this->storage = sys_get_temp_dir() . '/video-post-' . uniqid();
        File::ensureDirectoryExists($this->storage . '/app/telegram-videos');
        $this->app->useStoragePath($this->storage);

        Sleep::fake();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        Sleep::fake(false);
        parent::tearDown();
    }

    private function video(array $item = []): array
    {
        $path = $this->storage . '/app/telegram-videos/21-abc.mp4';
        file_put_contents($path, 'mp4 bytes');

        return $item + [
            'type' => 'video', 'link' => self::LINK, 'path' => $path, 'mime' => 'video/mp4', 'width' => 1280, 'height' => 720,
            'gif' => false, 'preview' => null, 'text' => 'Лев іде', 'post_id' => 101,
        ];
    }

    private function photo(int $postId): array
    {
        $path = $this->storage . "/$postId.png";
        file_put_contents($path, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
        ));

        return ['path' => $path, 'url' => "https://api.example.com/storage/telegram/photos/$postId.png", 'text' => 'Фото', 'post_id' => $postId];
    }

    /** Answers by a part of the address, the first that fits. */
    private function answer(array $answers): void
    {
        Http::fake(function (Request $request) use ($answers) {
            $this->requests[] = $request->method() . ' ' . strtok($request->url(), '?');
            foreach ($answers as $part => $answer) {
                if (str_contains($request->url(), $part)) {
                    return is_callable($answer) ? $answer($request) : $answer;
                }
            }

            return Http::response(['error' => 'not expected: ' . $request->url()], 500);
        });
    }

    private function blueskyAnswers(array $changes = []): array
    {
        $posts = 0;

        return $changes + [
            'describeRepo' => Http::response(['didDoc' => ['service' => [
                ['id' => '#other', 'serviceEndpoint' => 'https://other.example'],
                ['id' => '#atproto_pds', 'serviceEndpoint' => self::PDS],
            ]]]),
            self::PDS . '/xrpc/com.atproto.server.getServiceAuth' => Http::response(['token' => 'service-token']),
            'app.bsky.video.uploadVideo' => Http::response(['did' => 'did:plc:lion', 'jobId' => 'job1', 'state' => 'JOB_STATE_CREATED']),
            'app.bsky.video.getJobStatus' => Http::sequence()
                ->push(['jobStatus' => ['jobId' => 'job1', 'state' => 'JOB_STATE_ENCODING', 'progress' => 10]])
                ->push(['jobStatus' => ['jobId' => 'job1', 'state' => 'JOB_STATE_COMPLETED', 'blob' => self::BLOB]]),
            'uploadBlob' => Http::response(['blob' => ['ref' => 'image']]),
            'createRecord' => function () use (&$posts) {
                $posts++;

                return Http::response(['uri' => "at://post/$posts", 'cid' => "cid$posts"]);
            },
            'cardyb.bsky.app' => Http::response(['title' => 'Lion', 'description' => 'Channel', 'image' => '']),
            't.me' => Http::response('<html><head><title>Lion</title></head></html>'),
        ];
    }

    /** The records of the posts made on Bluesky */
    private function records(): array
    {
        return json_decode(Http::recorded(fn (Request $request) => str_ends_with($request->url(), 'createRecord'))
            ->map(fn (array $pair) => $pair[0]['record'])->values()->toJson(), true);
    }

    private function forwards(): array
    {
        return DB::table('post_forwards')->orderBy('from_id')->pluck('to_id', 'from_id')->all();
    }

    public function test_bluesky_prepares_the_video_before_the_post(): void
    {
        $this->answer($this->blueskyAnswers());

        (new Bluesky(2))->post(['text' => 'Лев', 'language' => 'uk', 'post_id' => 101], [21 => $this->video()]);

        $this->assertSame([
            'GET https://bsky.social/xrpc/com.atproto.repo.describeRepo',
            'GET ' . self::PDS . '/xrpc/com.atproto.server.getServiceAuth',
            'POST https://video.bsky.app/xrpc/app.bsky.video.uploadVideo',
            'GET https://video.bsky.app/xrpc/app.bsky.video.getJobStatus',
            'GET https://video.bsky.app/xrpc/app.bsky.video.getJobStatus',
            'POST https://bsky.social/xrpc/com.atproto.repo.createRecord',
        ], $this->requests);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'getServiceAuth')
            && $r->hasHeader('Authorization', 'Bearer jwt')
            && $r['aud'] === 'did:web:oyster.example.host.bsky.network' && $r['lxm'] === 'com.atproto.repo.uploadBlob');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'uploadVideo?did=did%3Aplc%3Alion&name=21-abc.mp4')
            && $r->hasHeader('Authorization', 'Bearer service-token') && $r->hasHeader('Content-Type', 'video/mp4')
            && $r->body() === 'mp4 bytes');
        $this->assertSame([
            '$type' => 'app.bsky.embed.video',
            'video' => self::BLOB,
            'alt' => 'Лев іде',
            'presentation' => 'default',
            'aspectRatio' => ['width' => 1280, 'height' => 720],
        ], $this->records()[0]['embed']);
        $this->assertSame([101 => 1], $this->forwards());
    }

    public function test_bluesky_takes_a_video_it_has_processed_before(): void
    {
        $this->answer($this->blueskyAnswers([
            'app.bsky.video.uploadVideo' => Http::response(['jobId' => 'job1', 'error' => 'already_exists', 'message' => 'Video already processed'], 409),
            'app.bsky.video.getJobStatus' => Http::response(['jobStatus' => ['jobId' => 'job1', 'state' => 'JOB_STATE_FAILED', 'error' => 'already_exists', 'blob' => self::BLOB]]),
        ]));

        (new Bluesky(2))->post(['text' => 'Лев', 'language' => 'uk', 'post_id' => 101], [21 => $this->video(['gif' => true])]);

        $this->assertSame('app.bsky.embed.video', $this->records()[0]['embed']['$type']);
        $this->assertSame('gif', $this->records()[0]['embed']['presentation']);
    }

    public function test_bluesky_survives_a_connection_reset_while_waiting(): void
    {
        $polls = 0;
        $this->answer($this->blueskyAnswers([
            'app.bsky.video.getJobStatus' => function (Request $request) use (&$polls) {
                if (++$polls === 1) {
                    throw new RequestException('cURL error 56: Recv failure: Connection reset by peer', $request->toPsrRequest());
                }

                return Http::response(['jobStatus' => ['jobId' => 'job1', 'state' => 'JOB_STATE_COMPLETED', 'blob' => self::BLOB]]);
            },
        ]));

        (new Bluesky(2))->post(['text' => 'Лев', 'language' => 'uk', 'post_id' => 101], [21 => $this->video()]);

        $this->assertSame('app.bsky.embed.video', $this->records()[0]['embed']['$type']);
    }

    public function test_bluesky_polls_no_job_when_the_upload_answers_with_the_blob(): void
    {
        $this->answer($this->blueskyAnswers([
            'app.bsky.video.uploadVideo' => Http::response(['jobId' => 'job1', 'error' => 'already_exists', 'blob' => self::BLOB], 409),
        ]));

        (new Bluesky(2))->post(['text' => 'Лев', 'language' => 'uk', 'post_id' => 101], [21 => $this->video()]);

        $this->assertSame(self::BLOB, $this->records()[0]['embed']['video']);
        $this->assertSame([], array_filter($this->requests, fn ($r) => str_contains($r, 'getJobStatus')));
    }

    public static function blueskyRefusals(): array
    {
        return [
            'daily limit' => [['app.bsky.video.uploadVideo' => fn () => Http::response(['error' => 'limit', 'message' => 'User has exceeded daily upload videos limit'], 401)], []],
            'not processed' => [['app.bsky.video.getJobStatus' => fn () => Http::response(['jobStatus' => ['jobId' => 'job1', 'state' => 'JOB_STATE_FAILED', 'error' => 'video_too_long']])], []],
            'never finished' => [['app.bsky.video.getJobStatus' => fn () => Http::response(['jobStatus' => ['jobId' => 'job1', 'state' => 'JOB_STATE_ENCODING']])], []],
            'an answer of another shape' => [['describeRepo' => fn () => Http::response(['didDoc' => ['service' => [['id' => '#atproto_pds', 'serviceEndpoint' => ['x']]]]])], []],
            'no token' => [['getServiceAuth' => fn () => Http::response(['error' => 'BadRequest'], 400)], []],
            'service down' => [['app.bsky.video.uploadVideo' => fn () => Http::response('', 503)], []],
            'unknown format' => [[], ['mime' => 'video/x-matroska']],
            'over 20 MB' => [[], ['path' => null]],
        ];
    }

    #[DataProvider('blueskyRefusals')]
    public function test_bluesky_gets_the_text_and_a_link_when_it_does_not_take_the_video(array $answers, array $item): void
    {
        $this->answer($this->blueskyAnswers($answers));

        (new Bluesky(2))->post(['text' => 'Лев', 'language' => 'uk', 'post_id' => 101], [21 => $this->video($item)]);

        $this->assertCount(1, $this->records());
        $record = $this->records()[0];
        $this->assertSame('Лев', $record['text']); // the link becomes a card
        $this->assertSame('app.bsky.embed.external', $record['embed']['$type']);
        $this->assertSame(self::LINK, $record['embed']['external']['uri']);
        $this->assertSame([101 => 1], $this->forwards());
    }

    public function test_bluesky_makes_a_thread_of_a_mixed_album(): void
    {
        $this->answer($this->blueskyAnswers());

        (new Bluesky(2))->post(['text' => 'Леви', 'language' => 'uk', 'post_id' => 100], [
            20 => $this->photo(100), 21 => $this->video(), 22 => $this->photo(102), 23 => $this->photo(103),
        ]);

        $records = $this->records();
        $this->assertSame(
            ['app.bsky.embed.images', 'app.bsky.embed.video', 'app.bsky.embed.images'],
            array_map(fn ($record) => $record['embed']['$type'], $records)
        );
        $this->assertSame([1, 2], [count($records[0]['embed']['images']), count($records[2]['embed']['images'])]);
        $this->assertSame(['Леви', '', ''], array_column($records, 'text'));
        $this->assertSame('at://post/2', $records[2]['reply']['parent']['uri']);
        $this->assertSame('at://post/1', $records[2]['reply']['root']['uri']);
        $this->assertSame([100 => 1, 101 => 2, 102 => 3, 103 => 3], $this->forwards());
        $this->assertSame(1, count(array_filter($this->requests, fn ($r) => str_contains($r, 'uploadVideo'))));
    }

    public function test_bluesky_keeps_the_photos_of_an_album_whose_video_is_refused(): void
    {
        $this->answer($this->blueskyAnswers());

        (new Bluesky(2))->post(['text' => 'Леви', 'language' => 'uk', 'post_id' => 100], [
            20 => $this->photo(100), 21 => $this->video(['path' => null]), 22 => $this->photo(102),
        ]);

        $this->assertCount(1, $this->records());
        $this->assertCount(2, $this->records()[0]['embed']['images']);
        $this->assertStringContainsString('t.me/lion/21', $this->records()[0]['text']);
        $this->assertSame([100 => 1, 101 => 1, 102 => 1], $this->forwards());
    }

    public function test_bluesky_gets_no_empty_post_when_a_photo_between_videos_is_refused(): void
    {
        $this->answer($this->blueskyAnswers([
            'xrpc/com.atproto.repo.uploadBlob' => Http::response(['error' => 'NotEnoughResources'], 503),
            'app.bsky.video.getJobStatus' => fn () => Http::response(['jobStatus' => ['jobId' => 'job1', 'state' => 'JOB_STATE_COMPLETED', 'blob' => self::BLOB]]),
        ]));

        (new Bluesky(2))->post(['text' => 'Леви', 'language' => 'uk', 'post_id' => 101], [
            21 => $this->video(), 22 => $this->photo(102), 23 => $this->video(['post_id' => 103]),
        ]);

        $records = $this->records();
        $this->assertSame(['app.bsky.embed.video', 'app.bsky.embed.video'], array_map(fn ($record) => $record['embed']['$type'], $records));
        $this->assertSame('at://post/1', $records[1]['reply']['parent']['uri']);
    }

    public function test_a_part_of_a_thread_that_bluesky_refuses_does_not_take_the_next_ones_with_it(): void
    {
        $posts = 0;
        $this->answer($this->blueskyAnswers(['createRecord' => function () use (&$posts) {
            return ++$posts === 2
                ? Http::response(['error' => 'InvalidRequest', 'message' => 'Could not find blob'], 400)
                : Http::response(['uri' => "at://post/$posts", 'cid' => "cid$posts"]);
        }]));

        (new Bluesky(2))->post(['text' => 'Леви', 'language' => 'uk', 'post_id' => 100], [
            20 => $this->photo(100), 21 => $this->video(), 22 => $this->photo(102),
        ]);

        $post = ['uri' => 'at://post/1', 'cid' => 'cid1'];
        $this->assertSame(['root' => $post, 'parent' => $post], $this->records()[2]['reply']);
        $this->assertSame([100 => 1, 102 => 2], $this->forwards());
    }

    public function test_bluesky_splits_photos_by_four_as_before(): void
    {
        $this->answer($this->blueskyAnswers());

        (new Bluesky(2))->post(['text' => 'Леви', 'language' => 'uk', 'post_id' => 100], array_map($this->photo(...), range(100, 105)));

        $this->assertSame([4, 2], array_map(fn ($record) => count($record['embed']['images']), $this->records()));
        $this->assertSame(['Леви', ''], array_column($this->records(), 'text'));
    }

    public function test_bluesky_puts_a_long_text_and_a_video_into_one_thread(): void
    {
        $this->answer($this->blueskyAnswers());

        (new Bluesky(2))->post(['text' => str_repeat('Лев іде. ', 50), 'language' => 'uk', 'post_id' => 101], [21 => $this->video()]);

        $this->assertCount(2, $this->records());
        $this->assertSame('app.bsky.embed.video', $this->records()[0]['embed']['$type']);
        $this->assertArrayNotHasKey('embed', $this->records()[1]);
    }

    public function test_nothing_is_posted_without_a_video_a_text_and_a_public_link(): void
    {
        $this->answer($this->blueskyAnswers());

        try {
            (new Bluesky(2))->post(['text' => '', 'language' => 'uk', 'post_id' => 101], [21 => $this->video(['path' => null, 'link' => null])]);
            $this->fail('Expected an exception');
        } catch (Exception $e) {
            $this->assertStringContainsString('no text or public link', $e->getMessage());
        }
        $this->assertSame([], $this->requests);
    }

    private function fediverseAnswers(string $version, array $changes = []): array
    {
        return $changes + [
            'api/v1/instance' => Http::response(['version' => $version]),
            'api/v2/media' => fn (Request $r) => Http::response(['id' => str_contains($r->body(), 'video/mp4') ? 'attach:7' : '55']),
            'api/v1/statuses' => Http::response(['id' => '900']),
        ];
    }

    private function statuses(): array
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), 'v1/statuses'))
            ->map(fn (array $pair) => $pair[0]->data())->values()->all();
    }

    /** Before 2024.08 its API takes only photos. */
    public function test_an_old_friendica_shows_the_video_from_our_address(): void
    {
        $this->answer($this->fediverseAnswers('2.8.0 (compatible; Friendica 2024.03)'));

        (new Fediverse(1))->post(['text' => 'Леви', 'language' => 'uk', 'post_id' => 100], [20 => $this->photo(100), 21 => $this->video()]);

        $this->assertSame("Леви\n\n[video]https://api.example.com/storage/telegram/videos/21-abc.mp4[/video]", $this->statuses()[0]['status']);
        $this->assertSame(['55'], $this->statuses()[0]['media_ids']); // the photo, as before
        $this->assertSame('mp4 bytes', file_get_contents($this->storage . '/app/public/telegram/videos/21-abc.mp4'));
        $this->assertSame([100 => 1, 101 => 1], $this->forwards());
        $this->assertSame(1, count(array_filter($this->requests, fn ($r) => str_contains($r, 'v2/media'))));
    }

    public function test_a_newer_friendica_takes_the_file(): void
    {
        $this->answer($this->fediverseAnswers('2.8.0 (compatible; Friendica 2026.05)'));

        (new Fediverse(1))->post(['text' => '', 'language' => 'uk', 'post_id' => 101], [21 => $this->video()]);

        $this->assertSame(['media_ids' => ['attach:7']], $this->statuses()[0]);
        $this->assertDirectoryDoesNotExist($this->storage . '/app/public');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'v2/media') && str_contains($r->body(), 'mp4 bytes')
            && str_contains($r->body(), 'filename="21-abc.mp4"'));
    }

    public function test_a_newer_friendica_that_refuses_the_file_shows_it_from_our_address(): void
    {
        $this->answer($this->fediverseAnswers('2.8.0 (compatible; Friendica 2026.05)', [
            'api/v2/media' => Http::response(['error' => 'Unprocessable Entity'], 422),
        ]));

        (new Fediverse(1))->post(['text' => 'Лев', 'language' => 'uk', 'post_id' => 101], [21 => $this->video()]);

        $this->assertStringContainsString('[video]https://api.example.com/', $this->statuses()[0]['status']);
    }

    public function test_mastodon_gets_the_post_after_it_has_processed_the_video(): void
    {
        $this->answer($this->fediverseAnswers('4.5.0', [
            'api/v2/media' => Http::response(['id' => '7', 'url' => null], 202),
            'api/v1/media/7' => Http::sequence()->push(['id' => '7'], 206)->push(['id' => '7', 'url' => 'https://x'], 200),
        ]));

        (new Fediverse(1))->post(['text' => 'Лев', 'language' => 'uk', 'post_id' => 101], [21 => $this->video()]);

        $this->assertSame(['status' => 'Лев', 'language' => 'uk', 'media_ids' => ['7']], $this->statuses()[0]);
        $this->assertSame('POST https://social.example/api/v1/statuses', end($this->requests));
        $this->assertCount(5, $this->requests);
    }

    public function test_mastodon_gets_photos_and_a_link_when_it_refuses_a_mixed_post(): void
    {
        $this->answer($this->fediverseAnswers('4.5.0', [
            'api/v1/statuses' => Http::sequence()
                ->push(['error' => 'Cannot attach a video to a post that already contains images'], 422)
                ->push(['id' => '900']),
        ]));

        (new Fediverse(1))->post(['text' => 'Леви', 'language' => 'uk', 'post_id' => 100], [20 => $this->photo(100), 21 => $this->video()]);

        $this->assertSame(['55', 'attach:7'], $this->statuses()[0]['media_ids']);
        $this->assertSame(
            ['status' => "Леви\n\n" . self::LINK, 'language' => 'uk', 'media_ids' => ['55']],
            $this->statuses()[1]
        );
        $this->assertSame([100 => 1, 101 => 1], $this->forwards());
    }

    public function test_a_server_busy_for_a_moment_still_gets_the_video(): void
    {
        $this->answer($this->fediverseAnswers('4.5.0', [
            'api/v2/media' => Http::response(['id' => '7', 'url' => null], 202),
            'api/v1/media/7' => Http::sequence()->push(['error' => 'Too many requests'], 429)->push('', 503)->push(['id' => '7'], 200),
            'api/v1/statuses' => Http::sequence()->push(['error' => 'Too many requests'], 429)->push('', 503)->push(['id' => '900']),
        ]));

        (new Fediverse(1))->post(['text' => 'Лев', 'language' => 'uk', 'post_id' => 101], [21 => $this->video()]);

        $this->assertSame(
            array_fill(0, 3, ['status' => 'Лев', 'language' => 'uk', 'media_ids' => ['7']]),
            $this->statuses()
        );
        $keys = Http::recorded(fn (Request $r) => str_ends_with($r->url(), 'v1/statuses'))->map(fn (array $pair) => $pair[0]->header('Idempotency-Key')[0]);
        $this->assertCount(1, $keys->unique());
        $this->assertSame([101 => 1], $this->forwards());
    }

    public function test_a_post_without_a_video_is_sent_once_as_before(): void
    {
        $this->answer($this->fediverseAnswers('4.5.0', ['api/v1/statuses' => Http::response(['error' => 'Too many requests'], 429)]));

        (new Fediverse(1))->post(['text' => 'Лев', 'language' => 'uk', 'post_id' => 100], [20 => $this->photo(100)]);

        $this->assertCount(1, $this->statuses());
    }

    public function test_a_server_that_refuses_the_file_gets_the_link(): void
    {
        $this->answer($this->fediverseAnswers('4.5.0', ['api/v2/media' => Http::response('Request Entity Too Large', 413)]));

        (new Fediverse(1))->post(['text' => 'Лев', 'language' => 'uk', 'post_id' => 101], [21 => $this->video()]);

        $this->assertSame(['status' => "Лев\n\n" . self::LINK, 'language' => 'uk'], $this->statuses()[0]);
    }

    public function test_a_format_browsers_do_not_play_gets_the_link_on_an_old_friendica(): void
    {
        $this->answer($this->fediverseAnswers('2.8.0 (compatible; Friendica 2024.03)'));

        (new Fediverse(1))->post(['text' => 'Лев', 'language' => 'uk', 'post_id' => 101], [21 => $this->video(['mime' => 'video/x-matroska'])]);

        $this->assertSame(['status' => "Лев\n\n" . self::LINK, 'language' => 'uk'], $this->statuses()[0]);
        $this->assertDirectoryDoesNotExist($this->storage . '/app/public');
    }

    public function test_a_public_copy_cut_short_is_not_taken_for_a_good_one(): void
    {
        $folder = $this->storage . '/app/public/telegram/videos';
        $files = File::partialMock();
        $files->shouldReceive('copy')->once()->andReturnUsing(function (string $from, string $to) {
            file_put_contents($to, 'mp4');

            return false;
        });
        $this->assertNull(TelegramVideo::publish($this->video()));
        $this->assertSame([], glob($folder . '/*'));

        File::clearResolvedInstances();
        $this->app->forgetInstance('files');
        $this->assertSame('https://api.example.com/storage/telegram/videos/21-abc.mp4', TelegramVideo::publish($this->video()));
        $this->assertSame([$folder . '/21-abc.mp4'], glob($folder . '/*'));
        $this->assertSame('mp4 bytes', file_get_contents($folder . '/21-abc.mp4'));
    }

    public function test_friendica_gets_video_tags(): void
    {
        $this->answer(['friendica.example' => Http::response('')]);

        (new Friendica())->post(['text' => 'Леви'], [
            20 => $this->photo(100), 21 => $this->video(), 22 => $this->video(['path' => null, 'link' => 'https://t.me/lion/22']),
        ]);

        Http::assertSent(fn (Request $r) => $r['msg'] === "Леви\n\nhttps://t.me/lion/22\n\n"
            . '[img=https://api.example.com/storage/telegram/photos/100.png]Фото[/img]'
            . '[video]https://api.example.com/storage/telegram/videos/21-abc.mp4[/video]');
    }

    public function test_one_link_stands_for_all_refused_videos_and_is_not_repeated(): void
    {
        $social = new class extends Social {
            public function post(array $textData = [], array $media = [], mixed $reply = null, mixed $root = null, mixed $quote = null): mixed
            {
                return $this->linkVideos($textData, $media);
            }
        };

        [$textData, $media] = $social->post(['text' => 'Лев'], [
            21 => $this->video(), 22 => $this->video(['link' => 'https://t.me/lion/22', 'post_id' => 102]),
        ]);
        $this->assertSame(['text' => "Лев\n\n" . self::LINK, 'linked_post_ids' => [101, 102]], [
            'text' => $textData['text'], 'linked_post_ids' => $textData['linked_post_ids'],
        ]);
        $this->assertSame([], $media);

        [$textData] = $social->post(['text' => 'Дивіться ' . self::LINK], [21 => $this->video()]);
        $this->assertSame('Дивіться ' . self::LINK, $textData['text']);

        [$textData] = $social->post(['text' => 'Дивіться ' . self::LINK . '5'], [21 => $this->video()]);
        $this->assertStringEndsWith("\n\n" . self::LINK, $textData['text']);
    }
}
