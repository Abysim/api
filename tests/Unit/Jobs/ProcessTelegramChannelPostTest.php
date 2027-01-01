<?php

namespace Tests\Unit\Jobs;

use App\Jobs\PostToSocial;
use App\Jobs\ProcessTelegramChannelPost;
use App\Models\Forward;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Longman\TelegramBot\Entities\Message;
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
        $forward = new Forward();
        $forward->forceFill(['id' => 4, 'from_connection' => 'telegram', 'from_id' => -100, 'to_connection' => 'bluesky', 'to_id' => 2]);

        (new ProcessTelegramChannelPost(new Message($message + [
            'message_id' => $id,
            'date' => 1,
            'chat' => array_filter(['id' => -100, 'type' => 'channel', 'title' => 'Lion', 'username' => $username]),
        ], 'test_bot'), new Collection([$forward])))->handle();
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

    /** What the other items of the album put into the cache while the head sleeps: seconds slept => change. */
    private function whileTheHeadWaits(array $changes): object
    {
        $waited = (object) ['seconds' => 0];
        Sleep::whenFakingSleep(function ($duration) use ($changes, $waited) {
            $waited->seconds += (int) $duration->totalSeconds;
            foreach ($changes as $second => $items) {
                if ($waited->seconds === $second) {
                    Cache::put(self::GROUP, array_replace(Cache::get(self::GROUP), $items), 180);
                }
            }
        });

        return $waited;
    }

    public function test_the_head_of_an_album_waits_for_a_slow_video(): void
    {
        $this->fakeCaptions(2);
        $loading = ['type' => 'video', 'link' => 'https://t.me/lion/22', 'isHead' => false];
        $waited = $this->whileTheHeadWaits([
            8 => [22 => $loading],
            56 => [22 => $loading + ['path' => '/tmp/22.mp4', 'text' => 'Підпис відео', 'preview' => null]],
        ]);

        $this->handle(['photo' => [['file_id' => 'photo-id', 'file_size' => 5]], 'caption' => 'Леви', 'media_group_id' => self::GROUP]);

        ['text' => $text, 'media' => $media] = $this->posted();
        $this->assertSame('Леви', $text);
        $this->assertSame([21, 22], array_keys($media));
        $this->assertSame('/tmp/22.mp4', $media[22]['path']);
        $this->assertSame('Підпис відео', $media[22]['text']);
        $this->assertSame(64, $waited->seconds);
    }

    public function test_the_head_waits_for_the_last_items_whose_jobs_start_late(): void
    {
        $this->fakeCaptions(1);
        $item = fn (int $id) => ['type' => 'video', 'link' => "https://t.me/lion/$id", 'isHead' => false, 'path' => "/tmp/$id.mp4", 'text' => "Відео $id"];
        $waited = $this->whileTheHeadWaits([
            8 => [22 => ['type' => 'video', 'link' => 'https://t.me/lion/22', 'isHead' => false]],
            24 => [22 => $item(22), 23 => $item(23)],
            32 => [24 => $item(24)],
        ]);

        $this->handle(['photo' => [['file_id' => 'photo-id', 'file_size' => 5]], 'caption' => 'Леви', 'media_group_id' => self::GROUP]);

        $this->assertSame([21, 22, 23, 24], array_keys($this->posted()['media']));
        $this->assertSame(40, $waited->seconds);
    }

    public function test_an_album_goes_out_without_a_photo_that_never_comes_and_with_the_link_of_such_a_video(): void
    {
        $this->fakeCaptions(1);
        $waited = $this->whileTheHeadWaits([8 => [
            22 => ['isHead' => false],
            23 => ['type' => 'video', 'link' => 'https://t.me/lion/23', 'isHead' => false],
        ]]);

        $this->handle(['video' => $this->video(), 'caption' => 'Леви', 'media_group_id' => self::GROUP]);

        $media = $this->posted()['media'];
        $this->assertSame([21, 23], array_keys($media));
        $this->assertSame('Опис 1', $media[21]['text']);
        $this->assertSame('https://t.me/lion/23', $media[23]['link']);
        $this->assertSame(80, $waited->seconds);
    }

    public function test_the_albums_text_stays_when_the_file_it_came_with_does_not_load(): void
    {
        $this->fakeCaptions(1);
        $this->whileTheHeadWaits([8 => [20 => ['isHead' => false, 'text' => 'Леви']]]);

        $this->handle(['photo' => [['file_id' => 'photo-id', 'file_size' => 5]], 'media_group_id' => self::GROUP]);

        ['text' => $text, 'media' => $media] = $this->posted();
        $this->assertSame('Леви', $text);
        $this->assertSame([21], array_keys($media));
        $this->assertSame('Опис 1', $media[21]['text']);
    }

    public function test_a_photo_that_does_not_load_does_not_hold_up_its_album(): void
    {
        $this->fileErrors['photo-id'] = 'Bad Request';

        $seen = null;
        Sleep::whenFakingSleep(function () use (&$seen) {
            $seen ??= Cache::get(self::GROUP);
        });
        Cache::put(self::GROUP, [20 => ['isHead' => true, 'text' => null]], 60);

        $this->handle(['photo' => [['file_id' => 'photo-id', 'file_size' => 5]], 'caption' => 'Леви', 'media_group_id' => self::GROUP]);

        $this->assertSame(['text' => 'Леви', 'isHead' => false, 'path' => null], $seen[21]);
        Queue::assertNothingPushed();
    }

    #[TestWith(['Bad Request'])]
    #[TestWith(['no connection'])]
    public function test_the_album_goes_out_when_its_heads_own_file_fails(string $error): void
    {
        $this->fileErrors['photo-id'] = $error;
        $video = ['type' => 'video', 'link' => 'https://t.me/lion/22', 'isHead' => false, 'path' => '/tmp/22.mp4', 'text' => 'Відео'];
        $this->whileTheHeadWaits([8 => [22 => $video]]);

        $this->handle(['photo' => [['file_id' => 'photo-id', 'file_size' => 5]], 'caption' => 'Леви', 'media_group_id' => self::GROUP]);

        ['text' => $text, 'media' => $media] = $this->posted();
        $this->assertSame('Леви', $text);
        $this->assertSame([22], array_keys($media));
        $this->assertSame(array_fill(0, 5, 'photo-id'), $this->askedFiles);
    }

    public function test_an_album_of_other_files_is_still_not_forwarded(): void
    {
        $this->handle(['document' => ['file_id' => 'f', 'mime_type' => 'application/pdf'], 'caption' => 'Звіт', 'media_group_id' => self::GROUP]);

        Queue::assertNothingPushed();
    }

    public function test_a_video_that_is_not_the_head_leaves_its_file_in_the_album(): void
    {
        Cache::put(self::GROUP, [20 => ['isHead' => true, 'path' => '/tmp/20.jpg', 'url' => 'u', 'text' => null]], 60);

        $this->handle(['video' => $this->video(['file_size' => 30_000_000]), 'caption' => 'Підпис', 'media_group_id' => self::GROUP]);

        Queue::assertNothingPushed();
        $item = Cache::get(self::GROUP)[21];
        $this->assertSame(['Підпис', false, 'video', null], [$item['text'], $item['isHead'], $item['type'], $item['path']]);
    }

    public function test_an_album_of_photos_waits_as_before(): void
    {
        $this->fakeCaptions(2);
        $waited = $this->whileTheHeadWaits([8 => [22 => ['isHead' => false, 'path' => $this->storage . '/22.jpg', 'url' => 'u', 'text' => null]]]);
        file_put_contents($this->storage . '/22.jpg', 'x');

        $this->handle(['photo' => [['file_id' => 'photo-id', 'file_size' => 5]], 'caption' => 'Леви', 'media_group_id' => self::GROUP]);

        $this->assertSame([21, 22], array_keys($this->posted()['media']));
        $this->assertSame(16, $waited->seconds);
    }
}
