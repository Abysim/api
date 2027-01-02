<?php

namespace Tests\Unit\Jobs;

use App\Helpers\TelegramAlbum;
use App\Jobs\PostToSocial;
use App\Jobs\ProcessTelegramChannelPost;
use App\Models\Forward;
use App\Telegram\Commands\ChannelpostCommand;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Longman\TelegramBot\Entities\Message;
use Longman\TelegramBot\Entities\Update;
use Longman\TelegramBot\Request;
use Longman\TelegramBot\Telegram;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Videos of Telegram channel posts on their way to PostToSocial, alone and in albums.
 */
class ProcessTelegramChannelPostTest extends TestCase
{
    private const GROUP = 'album-1';

    private string $storage;

    /** @var string[] file ids asked from Telegram */
    private array $askedFiles = [];

    /** @var array file id => error Telegram answers with */
    private array $fileErrors = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['telegram.bot.api_token' => '123456:test-token', 'telegram.bot.username' => 'test_bot', 'comprehend.region' => null]);
        $this->storage = sys_get_temp_dir() . '/channel-post-' . uniqid();
        File::ensureDirectoryExists($this->storage . '/app/public');
        $this->app->useStoragePath($this->storage);

        Queue::fake();
        // Never the server's own cache: there phpunit.xml's CACHE_DRIVER has no effect, because the config is cached.
        config(['cache.default' => 'array']);
        Cache::flush();
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/file/bot123456:test-token/*' => fn () => Http::response('file bytes')]);

        // The library's own requests: getFile and the download of a photo.
        Request::setClient(new Client(['base_uri' => 'https://api.telegram.org', 'handler' => function (RequestInterface $request, array $options) {
            if (!str_ends_with($request->getUri()->getPath(), 'getFile')) {
                file_put_contents($options['sink'], 'photo bytes');

                return \GuzzleHttp\Promise\Create::promiseFor(new Response(200, [], 'photo bytes'));
            }
            parse_str((string) $request->getBody(), $form);
            $this->askedFiles[] = $id = $form['file_id'];
            if (($this->fileErrors[$id] ?? null) === 'no connection') {
                throw new ConnectException('cURL error 7 for https://api.telegram.org/bot123456:test-token/getFile', $request);
            }

            return \GuzzleHttp\Promise\Create::promiseFor(new Response(200, [], json_encode(
                isset($this->fileErrors[$id])
                    ? ['ok' => false, 'error_code' => 400, 'description' => $this->fileErrors[$id]]
                    : ['ok' => true, 'result' => ['file_id' => $id, 'file_path' => "files/$id"]]
            )));
        }]));
    }

    protected function tearDown(): void
    {
        Request::setClient(new Client(['base_uri' => 'https://api.telegram.org']));
        File::deleteDirectory($this->storage);
        Sleep::fake(false);
        parent::tearDown();
    }

    private function video(array $fields = []): array
    {
        return $fields + [
            'file_id' => 'video-id', 'file_unique_id' => 'u', 'width' => 1280, 'height' => 720, 'duration' => 12,
            'mime_type' => 'video/mp4', 'file_size' => 5_000_000,
            'thumbnail' => ['file_id' => 'frame-id', 'file_unique_id' => 'f', 'width' => 320, 'height' => 180],
        ];
    }

    private function handle(array $message, int $id = 21, ?string $username = 'lion'): void
    {
        $this->job($message, $id, $username)->handle();
    }

    private function job(array $message, int $id = 21, ?string $username = 'lion'): ProcessTelegramChannelPost
    {
        $forward = new Forward();
        $forward->forceFill(['id' => 4, 'from_connection' => 'telegram', 'from_id' => -100, 'to_connection' => 'bluesky', 'to_id' => 2]);

        return new ProcessTelegramChannelPost($this->message($message, $id, $username), new Collection([$forward]));
    }

    private function message(array $message, int $id, ?string $username = 'lion'): Message
    {
        return new Message($message + [
            'message_id' => $id,
            'date' => 1,
            'chat' => array_filter(['id' => -100, 'type' => 'channel', 'title' => 'Lion', 'username' => $username]),
        ], 'test_bot');
    }

    private function fakeCaptions(int $count): void
    {
        OpenAI::fake(array_map(
            fn (int $i) => CreateResponse::fake(['choices' => [['message' => ['content' => "Опис $i"]]]]),
            range(1, $count)
        ));
    }

    /** @return array{text: string, media: array} what the only PostToSocial job carries */
    private function posted(): array
    {
        Queue::assertPushed(PostToSocial::class, 1);
        $job = Queue::pushed(PostToSocial::class)->first();

        return [
            'text' => (new ReflectionProperty($job, 'textData'))->getValue($job)['text'],
            'media' => (new ReflectionProperty($job, 'media'))->getValue($job),
        ];
    }

    public function test_a_video_goes_out_with_its_file_size_and_description(): void
    {
        $this->fakeCaptions(1);

        $this->handle(['video' => $this->video(), 'caption' => 'Лев']);

        ['text' => $text, 'media' => $media] = $this->posted();
        $this->assertSame('Лев', $text);
        $this->assertSame([21], array_keys($media));
        $this->assertSame('file bytes', file_get_contents($media[21]['path']));
        $this->assertStringStartsWith($this->storage . '/app/telegram-videos/21-', $media[21]['path']);
        $this->assertStringEndsWith('.mp4', $media[21]['path']);
        unset($media[21]['path'], $media[21]['preview']);
        $this->assertSame([
            'type' => 'video', 'link' => 'https://t.me/lion/21', 'mime' => 'video/mp4',
            'width' => 1280, 'height' => 720, 'gif' => false, 'text' => 'Опис 1',
        ], $media[21]);
        $this->assertSame(['video-id', 'frame-id'], $this->askedFiles);
        $this->assertDirectoryDoesNotExist($this->storage . '/app/public/telegram');
    }

    public function test_the_authors_cover_is_described_instead_of_the_small_frame(): void
    {
        $this->fakeCaptions(1);

        $this->handle(['video' => $this->video(['cover' => [
            ['file_id' => 'cover-small', 'width' => 90], ['file_id' => 'cover-large', 'width' => 1280],
        ]])]);

        $this->assertSame(['video-id', 'cover-large'], $this->askedFiles);
    }

    public function test_a_video_over_20_mb_goes_out_as_a_link(): void
    {
        $this->handle(['video' => $this->video(['file_size' => 20 * 1024 * 1024 + 1]), 'caption' => 'Лев']);

        $media = $this->posted()['media'];
        $this->assertNull($media[21]['path']);
        $this->assertSame('https://t.me/lion/21', $media[21]['link']);
        $this->assertSame('', $media[21]['text']);
        $this->assertSame([], $this->askedFiles);
    }

    public function test_a_file_telegram_does_not_give_goes_out_as_a_link(): void
    {
        $this->fileErrors['video-id'] = 'Bad Request: file is too big';

        $this->handle(['video' => $this->video(['file_size' => null])]);

        $this->assertNull($this->posted()['media'][21]['path']);
        $this->assertSame([], File::files($this->storage . '/app/telegram-videos'));
    }

    public function test_a_private_channel_has_no_link(): void
    {
        $this->fakeCaptions(1);

        $this->handle(['video' => $this->video()], 21, null);

        $this->assertNull($this->posted()['media'][21]['link']);
    }

    public function test_gifs_and_round_videos_go_the_same_way(): void
    {
        $this->fakeCaptions(2);

        $this->handle(['animation' => $this->video(), 'document' => ['file_id' => 'video-id']]);
        $this->assertTrue($this->posted()['media'][21]['gif']);

        Queue::fake();
        $this->handle(['video_note' => ['file_id' => 'round-id', 'length' => 384, 'duration' => 5, 'thumbnail' => ['file_id' => 'frame-id']]], 22);
        $media = $this->posted()['media'][22];
        $this->assertSame([384, 384, 'video/mp4', false], [$media['width'], $media['height'], $media['mime'], $media['gif']]);
        $this->assertSame('file bytes', file_get_contents($media['path']));
    }

    public function test_a_video_sent_as_a_file_goes_the_same_way(): void
    {
        $this->fakeCaptions(1);

        $this->handle(['document' => [
            'file_id' => 'file-id', 'mime_type' => 'video/quicktime', 'file_size' => 5,
            'thumbnail' => ['file_id' => 'frame-id', 'width' => 180, 'height' => 320],
        ], 'caption' => 'Лев']);

        $media = $this->posted()['media'][21];
        $this->assertSame(['video', 180, 320], [$media['type'], $media['width'], $media['height']]);
        $this->assertStringEndsWith('.mov', $media['path']);
    }

    public function test_other_files_are_still_not_forwarded(): void
    {
        $this->handle(['document' => ['file_id' => 'file-id', 'mime_type' => 'application/pdf'], 'caption' => 'Лев']);

        Queue::assertNothingPushed();
    }

    public function test_files_of_earlier_posts_are_deleted_after_a_day(): void
    {
        $this->fakeCaptions(1);
        $folder = $this->storage . '/app/telegram-videos';
        File::ensureDirectoryExists($folder);
        touch($folder . '/old.mp4', time() - 25 * 3600);
        touch($folder . '/new.mp4', time() - 3600);

        $this->handle(['video' => $this->video()]);

        $this->assertFileDoesNotExist($folder . '/old.mp4');
        $this->assertFileExists($folder . '/new.mp4');
    }

    /** An item of the album as Telegram sends it. */
    private function photo(?string $caption = null, string $file = 'photo-id'): array
    {
        return ['photo' => [['file_id' => $file, 'file_size' => 5]], 'caption' => $caption, 'media_group_id' => self::GROUP];
    }

    private function albumVideo(?string $caption = null, array $fields = []): array
    {
        return ['video' => $this->video($fields), 'caption' => $caption, 'media_group_id' => self::GROUP];
    }

    /** What the bot does as soon as the update of an item comes. */
    private function arrive(array $messages): void
    {
        foreach ($messages as $id => $message) {
            TelegramAlbum::of($this->message($message, $id))->add();
        }
    }

    /**
     * What happens while the head sleeps: seconds slept => callback.
     *
     * @return object its `seconds` is how long the head has waited
     */
    private function whileTheHeadWaits(array $events = []): object
    {
        $waited = (object) ['seconds' => 0];
        Sleep::whenFakingSleep(function ($duration) use ($events, $waited) {
            $waited->seconds += (int) $duration->totalSeconds;
            ($events[$waited->seconds] ?? fn () => null)();
        });

        return $waited;
    }

    /** The head's job after it went to the end of the queue. */
    private function queuedHead(): ProcessTelegramChannelPost
    {
        Queue::assertPushed(ProcessTelegramChannelPost::class, 1);
        $job = Queue::pushed(ProcessTelegramChannelPost::class)->first();
        Queue::fake();

        return $job;
    }

    /** @return object its `lines` are the warnings and errors logged from now on */
    private function collectWarnings(): object
    {
        $log = (object) ['lines' => []];
        Log::listen(function ($message) use ($log) {
            if ($message->level !== 'info') {
                $log->lines[] = $message->message;
            }
        });

        return $log;
    }

    public function test_an_album_of_photos_waits_as_before(): void
    {
        $this->fakeCaptions(2);
        $waited = $this->whileTheHeadWaits([8 => fn () => $this->handle($this->photo(), 22)]);
        $this->arrive([21 => $this->photo('Леви'), 22 => $this->photo()]);

        $this->handle($this->photo('Леви'));

        ['text' => $text, 'media' => $media] = $this->posted();
        $this->assertSame('Леви', $text);
        $this->assertSame([21, 22], array_keys($media));
        $this->assertSame(['Опис 1', 'Опис 2'], array_column($media, 'text'));
        $this->assertSame(16, $waited->seconds);
    }

    public function test_an_item_whose_update_comes_with_the_bots_next_poll_is_in_the_album(): void
    {
        $this->fakeCaptions(2);
        $waited = $this->whileTheHeadWaits([
            8 => fn () => $this->arrive([22 => $this->photo()]),
            24 => fn () => $this->handle($this->photo(), 22),
        ]);

        $this->handle($this->photo('Леви'));

        $this->assertSame([21, 22], array_keys($this->posted()['media']));
        $this->assertSame(24, $waited->seconds);
    }

    public function test_the_head_waits_for_a_slow_video(): void
    {
        $this->fakeCaptions(2);
        $waited = $this->whileTheHeadWaits([24 => fn () => $this->handle($this->albumVideo('Підпис відео'), 22)]);
        $this->arrive([21 => $this->photo('Леви'), 22 => $this->albumVideo('Підпис відео')]);

        $this->handle($this->photo('Леви'));

        ['text' => $text, 'media' => $media] = $this->posted();
        $this->assertSame('Леви', $text);
        $this->assertSame([21, 22], array_keys($media));
        $this->assertSame('file bytes', file_get_contents($media[22]['path']));
        $this->assertSame('Підпис відео', $media[22]['text']);
        $this->assertSame(24, $waited->seconds);
    }

    /** All the workers were busy, so the video's job started long after the photo's. */
    public function test_a_video_whose_job_starts_late_is_not_lost_when_a_photo_is_the_head(): void
    {
        $this->fakeCaptions(2);
        $waited = $this->whileTheHeadWaits();
        $this->arrive([21 => $this->photo('Леви'), 22 => $this->albumVideo()]);

        $this->handle($this->photo('Леви'));

        Queue::assertNotPushed(PostToSocial::class);
        $this->assertSame(32, $waited->seconds);
        $head = $this->queuedHead();

        $this->handle($this->albumVideo(), 22);
        Queue::assertNothingPushed();
        $this->askedFiles = [];
        $head->handle();

        ['text' => $text, 'media' => $media] = $this->posted();
        $this->assertSame('Леви', $text);
        $this->assertSame([21, 22], array_keys($media));
        $this->assertSame([null, 'video'], [$media[21]['type'] ?? null, $media[22]['type']]);
        $this->assertSame('photo bytes', file_get_contents($media[21]['path']));
        $this->assertSame('file bytes', file_get_contents($media[22]['path']));
        $this->assertSame([], $this->askedFiles, 'the head does not load its own file again');
        $this->assertSame(40, $waited->seconds);
    }

    public function test_a_photo_album_queued_behind_videos_goes_out_whole(): void
    {
        $this->fakeCaptions(10);
        $ids = range(21, 30);
        $photos = array_combine($ids, array_map(fn (int $id) => $this->photo($id === 21 ? 'Леви' : null), $ids));
        $this->arrive($photos);

        // Videos hold the other workers: in the head's first round two more photos get one, in the second the rest.
        $this->whileTheHeadWaits([
            8 => fn () => $this->handle($photos[22], 22),
            16 => fn () => $this->handle($photos[23], 23),
            40 => fn () => array_map(fn (int $id) => $this->handle($photos[$id], $id), range(24, 30)),
        ]);
        $this->handle($photos[21]);
        $this->queuedHead()->handle();

        ['text' => $text, 'media' => $media] = $this->posted();
        $this->assertSame('Леви', $text);
        $this->assertSame($ids, array_keys($media));
    }

    public function test_an_album_goes_out_without_a_photo_that_never_comes_and_with_the_link_of_such_a_video(): void
    {
        $this->fakeCaptions(1);
        $waited = $this->whileTheHeadWaits();
        $log = $this->collectWarnings();
        $this->arrive([21 => $this->albumVideo('Леви'), 22 => $this->photo(), 23 => $this->albumVideo()]);

        $this->handle($this->albumVideo('Леви'));
        for ($round = 2; $round <= 5; $round++) {
            $this->queuedHead()->handle();
        }

        $media = $this->posted()['media'];
        $this->assertSame([21, 23], array_keys($media));
        $this->assertSame('Опис 1', $media[21]['text']);
        $this->assertSame(['https://t.me/lion/23', ''], [$media[23]['link'], $media[23]['text']]);
        $this->assertSame(5 * 32, $waited->seconds);
        $this->assertSame([
            '22: not loaded in time, the album goes out without this photo',
            '23: not loaded in time, the album goes out with a link to this video',
        ], array_values(preg_grep('/in time/', $log->lines)));
    }

    public function test_an_item_that_comes_after_its_album_goes_out_as_a_reply(): void
    {
        $this->fakeCaptions(2);
        $this->postsTable();
        $log = $this->collectWarnings();
        $this->handle($this->photo('Леви'));
        $this->assertSame([21], array_keys($this->posted()['media']));
        DB::table('posts')->insert(['connection' => 'telegram', 'connection_id' => -100, 'post_id' => 21, 'parent_post_id' => 21, 'root_post_id' => 21]);

        Queue::fake();
        $this->arrive([22 => $this->albumVideo()]);
        $this->handle($this->albumVideo(), 22);

        $this->assertSame([22], array_keys($this->posted()['media']));
        $job = Queue::pushed(PostToSocial::class)->first();
        $this->assertSame('21', (string) (new ReflectionProperty($job, 'reply'))->getValue($job)->post_id);
        $this->assertContains('22: the album is already out without this item, it goes out on its own', $log->lines);

        // Once, also when Telegram sends the update again.
        Queue::fake();
        $this->handle($this->albumVideo(), 22);
        Queue::assertNothingPushed();
    }

    public function test_an_item_without_a_file_that_comes_after_its_album(): void
    {
        $this->fakeCaptions(1);
        $this->postsTable();
        $this->fileErrors['broken-id'] = 'Bad Request';
        $this->handle($this->photo('Леви'));

        Queue::fake();
        $this->handle($this->photo(null, 'broken-id'), 22);
        Queue::assertNothingPushed();

        $this->handle($this->albumVideo(null, ['file_size' => 30_000_000]), 23);
        $media = $this->posted()['media'];
        $this->assertSame([23], array_keys($media));
        $this->assertSame([null, 'https://t.me/lion/23'], [$media[23]['path'], $media[23]['link']]);
    }

    public function test_a_video_whose_link_is_out_does_not_follow_its_album(): void
    {
        $this->fakeCaptions(1);
        $this->postsTable();
        $this->arrive([21 => $this->photo('Леви'), 22 => $this->albumVideo()]);
        $this->handle($this->photo('Леви'));
        for ($round = 2; $round <= 5; $round++) {
            $this->queuedHead()->handle();
        }
        $this->assertSame('https://t.me/lion/22', $this->posted()['media'][22]['link']);

        Queue::fake();
        $this->handle($this->albumVideo(), 22);

        Queue::assertNothingPushed();
    }

    public function test_an_albums_items_go_out_in_the_order_of_their_posts(): void
    {
        $this->fakeCaptions(3);
        $this->arrive([22 => $this->photo(), 23 => $this->photo(), 21 => $this->photo('Леви')]);
        $this->handle($this->photo(), 23);
        $this->handle($this->photo('Леви'));

        $this->handle($this->photo(), 22);

        ['text' => $text, 'media' => $media] = $this->posted();
        $this->assertSame('Леви', $text);
        $this->assertSame([21, 22, 23], array_keys($media));
    }

    public function test_an_album_goes_out_once(): void
    {
        $this->fakeCaptions(1);
        $this->handle($this->photo('Леви'));
        $this->posted();

        Queue::fake();
        $this->handle($this->photo('Леви'));

        Queue::assertNothingPushed();
    }

    public function test_an_album_has_one_head_whichever_job_starts_first(): void
    {
        $this->fakeCaptions(3);
        $this->arrive([21 => $this->photo('Леви'), 22 => $this->photo(), 23 => $this->photo()]);

        $this->handle($this->photo(), 23);
        $this->handle($this->photo(), 22);
        Queue::assertNothingPushed();
        $this->handle($this->photo('Леви'));

        $this->assertSame([21, 22, 23], array_keys($this->posted()['media']));
    }

    public function test_the_other_items_do_not_hold_their_worker(): void
    {
        $this->arrive([21 => $this->photo('Леви'), 22 => $this->photo()]);

        $this->handle($this->photo(), 22);

        Sleep::assertNeverSlept();
    }

    public function test_the_albums_text_stays_when_the_file_it_came_with_does_not_load(): void
    {
        $this->fakeCaptions(1);
        $this->fileErrors['broken-id'] = 'Bad Request';
        $this->whileTheHeadWaits([8 => fn () => $this->handle($this->photo('Леви', 'broken-id'), 20)]);

        $this->handle($this->photo());

        ['text' => $text, 'media' => $media] = $this->posted();
        $this->assertSame('Леви', $text);
        $this->assertSame([21], array_keys($media));
        $this->assertSame('Опис 1', $media[21]['text']);
    }

    public function test_a_photo_that_does_not_load_does_not_hold_up_its_album(): void
    {
        $this->fakeCaptions(1);
        $this->fileErrors['broken-id'] = 'Bad Request';
        $waited = $this->whileTheHeadWaits([8 => fn () => $this->handle($this->photo(null, 'broken-id'), 22)]);
        $this->arrive([21 => $this->photo('Леви'), 22 => $this->photo(null, 'broken-id')]);

        $this->handle($this->photo('Леви'));

        $this->assertSame([21], array_keys($this->posted()['media']));
        $this->assertSame(16, $waited->seconds);
    }

    #[TestWith(['Bad Request'])]
    #[TestWith(['no connection'])]
    public function test_the_album_goes_out_when_its_heads_own_file_fails(string $error): void
    {
        $this->fileErrors['photo-id'] = $error;
        $this->whileTheHeadWaits([8 => fn () => $this->handle($this->albumVideo('Відео'), 22)]);

        $this->handle($this->photo('Леви'));

        ['text' => $text, 'media' => $media] = $this->posted();
        $this->assertSame('Леви', $text);
        $this->assertSame([22], array_keys($media));
        $this->assertSame('Відео', $media[22]['text']);
        $this->assertSame(array_fill(0, 5, 'photo-id'), array_slice($this->askedFiles, 0, 5));
    }

    public function test_an_album_of_other_files_is_still_not_forwarded(): void
    {
        $this->handle(['document' => ['file_id' => 'f', 'mime_type' => 'application/pdf'], 'caption' => 'Звіт', 'media_group_id' => self::GROUP]);

        Queue::assertNothingPushed();
    }

    public function test_a_large_video_in_an_album_goes_out_as_a_link(): void
    {
        $this->fakeCaptions(1);
        $this->arrive([21 => $this->photo('Леви'), 22 => $this->albumVideo('Підпис', ['file_size' => 30_000_000])]);
        $this->handle($this->albumVideo('Підпис', ['file_size' => 30_000_000]), 22);

        $this->handle($this->photo('Леви'));

        $item = $this->posted()['media'][22];
        $this->assertSame(['Підпис', 'video', null, 'https://t.me/lion/22'], [$item['text'], $item['type'], $item['path'], $item['link']]);
    }

    public function test_the_bot_adds_an_albums_items_to_it_before_their_jobs_start(): void
    {
        $this->useDatabase();
        Schema::create('forwards', function (Blueprint $t) {
            $t->id();
            foreach (['from_connection', 'from_id', 'to_connection', 'to_id'] as $column) {
                $t->string($column);
            }
            $t->timestamps();
            $t->softDeletes();
        });
        DB::table('forwards')->insert(['from_connection' => 'telegram', 'from_id' => '-100', 'to_connection' => 'bluesky', 'to_id' => 2]);

        $bot = new Telegram('123456:test-token', 'test_bot');
        foreach ([21 => $this->photo('Леви'), 22 => $this->albumVideo()] as $id => $message) {
            $update = new Update(['update_id' => $id, 'channel_post' => $this->message($message, $id)->getRawData()], 'test_bot');
            (new ChannelpostCommand($bot, $update))->execute();
        }

        Queue::assertPushed(ProcessTelegramChannelPost::class, 2);
        $this->assertFalse(TelegramAlbum::of($this->message($this->photo(), 21))->isLoaded());
        $this->assertSame(['head' => 21, 'items' => [
            21 => ['text' => 'Леви'],
            22 => ['text' => null, 'type' => 'video', 'link' => 'https://t.me/lion/22'],
        ]], Cache::get('telegram:album:' . self::GROUP));
    }

    private function useDatabase(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
    }

    private function postsTable(): void
    {
        $this->useDatabase();
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            foreach (['connection', 'connection_id', 'post_id', 'parent_post_id', 'root_post_id'] as $column) {
                $t->string($column);
            }
            $t->timestamps();
        });
    }
}
