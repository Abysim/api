<?php

namespace Tests\Unit\Http\Controllers;

use App\Enums\FlickrPhotoStatus;
use App\Http\Controllers\FlickrPhotoController;
use App\Http\Controllers\NewsController;
use App\Models\FlickrPhoto;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use JeroenG\Flickr\FlickrLaravelFacade;
use JeroenG\Flickr\Response as FlickrResponse;
use Longman\TelegramBot\Entities\Message;
use Longman\TelegramBot\Entities\ServerResponse;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * Runs the hourly flickr-photo processing on an in-memory SQLite table. https:// is served from a temporary folder
 * (FakeHttps below); an address whose file isn't there fails in fopen() just as a 403 from live.staticflickr.com does.
 * Photos have a perceptual_hash, because the duplicate query is MySQL-only (BIT_COUNT, ^).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class FlickrPhotoControllerProcessTest extends TestCase
{
    private const MESSAGE_ID = 777;

    private string $dir;

    private const CDN = 'https://live.staticflickr.com/65535/';

    /** @var array<int, array[]|int|Throwable> by photo id: sizes, a Flickr error code or an exception */
    private array $sizes = [];

    /** @var int|Throwable|null for the license check: a Flickr error code, an exception, or null for a valid license */
    private int|Throwable|null $license = null;

    /** @var int|null Flickr error code for getInfo */
    private ?int $info = null;

    /** @var Throwable|null error of the photo search */
    private ?Throwable $search = null;

    private $news;

    private $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        // Before LOAD_TIME, so that no photo search runs
        Carbon::setTestNow('2026-12-23 10:00:00');

        $this->dir = sys_get_temp_dir() . '/flickr-process-' . uniqid();
        File::makeDirectory($this->dir . '/live.staticflickr.com/65535', 0755, true);
        FakeHttps::$dir = $this->dir;
        stream_wrapper_unregister('https');
        stream_wrapper_register('https', FakeHttps::class);
        $this->app->useStoragePath($this->dir . '/storage');

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'filesystems.default' => 'local',
            'filesystems.disks.local.root' => $this->dir . '/storage/app',
            'telegram.admins' => '1',
            'services.flickr.key' => 'flickr-test-key',
            'services.mcp.token' => 'mcp-test-token',
            'services.photo_filter.token' => 'photo-filter-test-token',
        ]);

        Schema::create('flickr_photos', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            foreach (['secret', 'owner', 'owner_username', 'owner_realname', 'title', 'description', 'tags', 'url',
                         'source_url', 'thumbnail_url', 'filename', 'classification', 'publish_title', 'publish_tags'] as $column) {
                $t->text($column)->nullable();
            }
            $t->integer('status')->default(0);
            $t->bigInteger('perceptual_hash')->nullable();
            $t->integer('thumbnail_width')->nullable();
            $t->integer('thumbnail_height')->nullable();
            $t->bigInteger('message_id')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('taken_at')->nullable();
            $t->timestamp('posted_at')->nullable();
            $t->timestamps();
        });
        Schema::create('excluded_tags', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });

        Http::preventStrayRequests();
        Http::fake(['*microsoft/resnet-50' => Http::response(['result' => [['label' => 'lion', 'score' => 0.9]]])]);

        $this->news = Mockery::mock(NewsController::class)->makePartial();
        $this->news->shouldReceive('process')->byDefault();
        $this->app->instance(NewsController::class, $this->news);

        $message = Mockery::mock(Message::class);
        $message->shouldReceive('getMessageId')->andReturn(self::MESSAGE_ID);
        $response = Mockery::mock(ServerResponse::class);
        $response->shouldReceive('isOk')->andReturn(true);
        $response->shouldReceive('getResult')->andReturn($message);
        $this->telegram = Mockery::mock('alias:Longman\TelegramBot\Request');
        $this->telegram->shouldReceive('sendPhoto')->andReturn($response)->byDefault();
        $this->telegram->shouldReceive('editMessageReplyMarkup')->andReturn($response)->byDefault();

        FlickrLaravelFacade::shouldReceive('request')->andReturnUsing(function (string $method, array $params) {
            [$name, $answer] = match ($method) {
                'flickr.photos.getSizes' => ['sizes', $this->sizes[$params['photo_id']]],
                'flickr.photos.licenses.getLicenseHistory' => ['license_history', $this->license],
                'flickr.photos.getInfo' => ['photo', $this->info],
                'flickr.photos.search' => ['photos', $this->search],
            };
            if ($answer instanceof Throwable) {
                throw $answer;
            }

            return new FlickrResponse(new Response(200, [], serialize(match (true) {
                is_int($answer) => ['stat' => 'fail', 'code' => $answer, 'message' => "Error $answer"],
                $name === 'sizes' => ['stat' => 'ok', 'sizes' => ['size' => $answer]],
                default => ['stat' => 'ok', $name => [['date_change' => 1, 'old_license' => 11, 'new_license' => '']]],
            })));
        });

        Log::spy();
    }

    protected function tearDown(): void
    {
        stream_wrapper_restore('https');
        File::deleteDirectory($this->dir);
        Carbon::setTestNow();
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @param string[] $unavailable suffixes of the listed sizes that can't be downloaded
     */
    private function photoSizes(int $id, array $unavailable = []): array
    {
        $sizes = [];
        foreach (['m' => 240, 'w' => 400, 'z' => 640, 'c' => 800, 'b' => 1024, 'h' => 1600, 'k' => 2048, 'o' => 1900] as $suffix => $width) {
            if (!in_array($suffix, $unavailable)) {
                $this->putImage("{$id}_{$suffix}.jpg", $width);
            }
            $sizes[] = $this->sizeEntry("{$id}_{$suffix}.jpg", $width);
        }

        return $sizes;
    }

    private function sizeEntry(string $name, int $width): array
    {
        return ['width' => $width, 'height' => intdiv($width * 2, 3), 'source' => self::CDN . $name];
    }

    private function cdnPath(string $name): string
    {
        return $this->dir . '/live.staticflickr.com/65535/' . $name;
    }

    private function putImage(string $name, int $width): void
    {
        imagejpeg(imagecreatetruecolor(intdiv($width, 100), 2), $this->cdnPath($name));
    }

    private function makeApproved(int $id, array $attributes = []): FlickrPhoto
    {
        $this->sizes[$id] ??= $this->photoSizes($id);

        return $this->makePhoto($id, $attributes + [
            'status' => FlickrPhotoStatus::APPROVED,
            'filename' => "{$id}_h.jpg",
            'publish_tags' => '#лев',
            'classification' => [['label' => 'lion', 'score' => 0.9]],
        ]);
    }

    private function makePhoto(int $id, array $attributes = []): FlickrPhoto
    {
        $photo = new FlickrPhoto();
        $photo->forceFill($attributes + [
            'id' => $id,
            'secret' => 's',
            'owner' => 'o',
            'owner_username' => 'author',
            'title' => 'Lion',
            'description' => '',
            'tags' => ['lion'],
            'url' => "https://www.flickr.com/photos/o/$id/",
            'status' => FlickrPhotoStatus::CREATED,
            'publish_title' => 'Лев',
            'perceptual_hash' => $id,
        ])->save();

        return $photo;
    }

    private function assertLogged(string $level, string $start): void
    {
        Log::shouldHaveReceived($level)->withArgs(fn ($message) => str_starts_with($message, $start));
    }

    public function test_largest_size_is_used_when_available(): void
    {
        $this->sizes[1] = $this->photoSizes(1);
        $this->makePhoto(1);

        (new FlickrPhotoController())->process();

        $photo = FlickrPhoto::find(1);
        $this->assertSame('1_o.jpg', $photo->filename);
        $this->assertSame(self::CDN . "1_o.jpg", $photo->source_url);
        $this->assertSame(FlickrPhotoStatus::PENDING_REVIEW, $photo->status);
    }

    public function test_next_size_is_used_when_original_is_unavailable(): void
    {
        $this->sizes[1] = $this->photoSizes(1, ['o']);
        $this->makePhoto(1);

        (new FlickrPhotoController())->process();

        $photo = FlickrPhoto::find(1);
        $this->assertSame('1_h.jpg', $photo->filename);
        $this->assertSame(self::CDN . "1_h.jpg", $photo->source_url);
        $this->assertFileEquals($this->cdnPath('1_h.jpg'), $photo->getFilePath());
        $this->assertSame(self::CDN . "1_z.jpg", $photo->thumbnail_url);
        $this->assertSame('lion', $photo->classification[0]['label']);
        $this->assertSame(FlickrPhotoStatus::PENDING_REVIEW, $photo->status);
        $this->assertSame(self::MESSAGE_ID, $photo->message_id);
        $this->assertLogged('warning', '1: Photo size unavailable: ');
    }

    public function test_unavailable_file_leaves_photo_untouched_and_does_not_stop_the_rest(): void
    {
        // The small sizes are there, but the photo must not be published as a thumbnail
        $this->sizes[1] = $this->photoSizes(1, ['o', 'h', 'b']);
        $this->sizes[2] = $this->photoSizes(2);
        $this->makePhoto(1);
        $this->makePhoto(2);

        (new FlickrPhotoController())->process();

        $photo = FlickrPhoto::find(1);
        $this->assertSame(FlickrPhotoStatus::CREATED, $photo->status);
        $this->assertNull($photo->filename);
        $this->assertNull($photo->source_url);
        $this->assertNull($photo->classification);
        $this->assertLogged('error', '1: Photo file not loaded');
        $this->assertSame(FlickrPhotoStatus::PENDING_REVIEW, FlickrPhoto::find(2)->status);
    }

    public function test_exception_on_one_photo_is_logged_with_its_id_and_does_not_stop_the_rest(): void
    {
        $this->sizes[1] = new RuntimeException('Flickr is down');
        $this->sizes[2] = $this->photoSizes(2);
        $this->makePhoto(1);
        $this->makePhoto(2);

        (new FlickrPhotoController())->process();

        $this->assertSame(FlickrPhotoStatus::CREATED, FlickrPhoto::find(1)->status);
        $this->assertLogged('error', '1: Photo processing failed: RuntimeException: Flickr is down');
        $this->assertSame(FlickrPhotoStatus::PENDING_REVIEW, FlickrPhoto::find(2)->status);
    }

    public function test_publishing_check_keeps_the_address_of_the_stored_size(): void
    {
        $this->sizes[1] = $this->photoSizes(1, ['o']);
        $photo = $this->makePhoto(1, [
            'status' => FlickrPhotoStatus::APPROVED,
            'filename' => '1_h.jpg',
            'source_url' => self::CDN . "1_h.jpg",
            'classification' => [['label' => 'lion', 'score' => 0.9]],
        ]);

        $error = (new ReflectionMethod(FlickrPhotoController::class, 'checkPhotoFile'))
            ->invoke(new FlickrPhotoController(), $photo);

        $this->assertNull($error);
        $this->assertSame(self::CDN . "1_h.jpg", $photo->source_url);
        $this->assertSame(self::CDN . "1_z.jpg", $photo->thumbnail_url);
    }

    public function test_photo_without_file_is_tried_for_publishing_once_per_run(): void
    {
        $this->sizes[1] = $this->photoSizes(1, ['o', 'h', 'b']);
        $this->makePhoto(1, [
            'status' => FlickrPhotoStatus::PENDING_REVIEW,
            'message_id' => 5,
            'publish_tags' => '#лев',
            'classification' => [['label' => 'lion', 'score' => 0.9]],
        ]);
        $this->telegram->shouldReceive('sendMessage')->once()
            ->withArgs(fn ($data) => $data['text'] === 'Photo file missing!');

        (new FlickrPhotoController())->process();

        $this->assertSame(FlickrPhotoStatus::PENDING_REVIEW, FlickrPhoto::find(1)->status);
    }

    public function test_failure_while_publishing_does_not_stop_news_and_photos(): void
    {
        $this->makeApproved(1);
        $this->license = new RuntimeException("Flickr is down: https://api.flickr.com/?api_key=flickr-test-key\nbody");
        $this->sizes[2] = $this->photoSizes(2);
        $this->makePhoto(2);
        $this->news->shouldReceive('process')->once();

        (new FlickrPhotoController())->process();

        $this->assertSame(FlickrPhotoStatus::APPROVED, FlickrPhoto::find(1)->status);
        $this->assertSame(FlickrPhotoStatus::PENDING_REVIEW, FlickrPhoto::find(2)->status);
        Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_starts_with($message, 'Flickr photo publishing error: ')
            && !str_contains($message, 'flickr-test-key') && !str_contains($message, "\n"));
    }

    public function test_license_error_of_the_api_does_not_mark_photos_as_removed(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->makeApproved($id);
        }
        $this->license = 105;
        $this->telegram->shouldNotReceive('sendMessage');

        (new FlickrPhotoController())->process();

        $this->assertSame(3, FlickrPhoto::where('status', FlickrPhotoStatus::APPROVED)->count());
    }

    public function test_photo_deleted_from_flickr_is_marked_as_removed_before_publishing(): void
    {
        $this->makeApproved(1);
        $this->license = 1;
        $this->telegram->shouldReceive('sendMessage')->once();

        (new FlickrPhotoController())->process();

        $this->assertSame(FlickrPhotoStatus::REMOVED_BY_AUTHOR, FlickrPhoto::find(1)->status);
    }

    public function test_license_server_error_is_logged_without_the_api_key(): void
    {
        $this->license = new ServerException(
            "Server error: `GET https://api.flickr.com/?api_key=flickr-test-key`\nbody",
            new Request('GET', 'https://api.flickr.com/'),
            new Response(500)
        );

        $license = (new ReflectionMethod(FlickrPhotoController::class, 'loadPhotoLicense'))
            ->invoke(new FlickrPhotoController(), $this->makePhoto(1));

        $this->assertNotSame('', $license);
        Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_starts_with($message, '1: License history error: ')
            && !str_contains($message, 'flickr-test-key') && !str_contains($message, "\n"));
    }

    private function runWithNewPhotos(int ...$ids): void
    {
        foreach ($ids as $id) {
            $this->sizes[$id] = $this->photoSizes($id);
            $this->makePhoto($id);
        }
        (new FlickrPhotoController())->process();
    }

    /** New photos whose files Flickr doesn't give, $count runs before. */
    private function makePhotosWithoutFile(array $ids, int $count): void
    {
        foreach ($ids as $id) {
            $this->sizes[$id] = $this->photoSizes($id, ['o', 'h', 'b']);
            $this->makePhoto($id);
            Cache::put("flickr_photo_file_failures_$id", $count, now()->addDays(30));
        }
    }

    private function givenUpIds(): array
    {
        return FlickrPhoto::where('status', FlickrPhotoStatus::REMOVED_BY_AUTHOR)->orderBy('id')->pluck('id')->all();
    }

    private function telegramResponse(bool $isOk): ServerResponse
    {
        $response = Mockery::mock(ServerResponse::class);
        $response->shouldReceive('isOk')->andReturn($isOk);
        $response->shouldReceive('getDescription')->andReturn('Too Many Requests');

        return $response;
    }

    public function test_new_photo_without_file_is_given_up_after_the_limit(): void
    {
        $this->makePhotosWithoutFile([1], 46);
        $this->info = 1;
        $this->makePhoto(2, ['url' => null]);
        Cache::put('flickr_photo_file_failures_2', 46);
        $this->telegram->shouldReceive('sendMessage')->once()->andReturn($this->telegramResponse(true))
            ->withArgs(fn ($data) => str_ends_with(
                $data['text'],
                "runs: 2\nhttps://www.flickr.com/photos/o/1/\nhttps://www.flickr.com/photos/o/2/"
            ));

        $this->runWithNewPhotos(3, 4, 5);
        $this->assertSame([], $this->givenUpIds());

        $this->runWithNewPhotos(6, 7, 8);
        $this->assertSame([1, 2], $this->givenUpIds());
        $this->assertNull(Cache::get('flickr_photo_file_failures_1'));
    }

    public function test_runs_that_get_no_file_at_all_do_not_count_towards_the_limit(): void
    {
        $this->makePhotosWithoutFile([1, 2], 47);
        $this->sizes[2] = array_map(
            fn ($size) => ['source' => $size['source'] . '?new=1'] + $size,
            $this->photoSizes(2)
        );
        $this->telegram->shouldNotReceive('sendMessage');

        (new FlickrPhotoController())->process();

        $this->assertSame([], $this->givenUpIds());
        $this->assertSame(47, Cache::get('flickr_photo_file_failures_1'));
        $this->assertLogged('warning', 'Photos without a file: 2, loaded: 0, run not counted');
    }

    public function test_run_that_misses_as_many_files_as_it_gets_does_not_count_towards_the_limit(): void
    {
        $this->makePhotosWithoutFile([1, 2], 47);
        $this->telegram->shouldNotReceive('sendMessage');

        $this->runWithNewPhotos(3, 4);

        $this->assertSame([], $this->givenUpIds());
        $this->assertSame(47, Cache::get('flickr_photo_file_failures_1'));
        $this->assertLogged('warning', 'Photos without a file: 2, loaded: 2, run not counted');
    }

    public function test_every_counted_run_renews_the_term_of_the_counter(): void
    {
        $this->makePhotosWithoutFile([1], 5);

        $this->travel(29)->days();
        $this->runWithNewPhotos(2, 3);
        $this->travel(29)->days();
        $this->runWithNewPhotos(4, 5);

        $this->assertSame(7, Cache::get('flickr_photo_file_failures_1'));
    }

    public function test_status_changed_during_the_run_is_kept(): void
    {
        $this->makePhotosWithoutFile([1], 47);
        $this->telegram->shouldNotReceive('sendMessage');
        // Declined in the bot while the last photo of the run is processed
        FlickrPhoto::updated(function (FlickrPhoto $photo) {
            if ($photo->id == 3) {
                FlickrPhoto::whereKey(1)->toBase()->update(['status' => FlickrPhotoStatus::REJECTED_MANUALLY->value]);
            }
        });

        $this->runWithNewPhotos(2, 3);

        $this->assertSame(FlickrPhotoStatus::REJECTED_MANUALLY, FlickrPhoto::find(1)->status);
    }

    public function test_error_on_one_photo_does_not_stop_the_count_and_the_note(): void
    {
        $this->makePhotosWithoutFile([1, 2, 3], 47);
        FlickrPhoto::saving(function (FlickrPhoto $photo) {
            if ($photo->id == 2 && $photo->status == FlickrPhotoStatus::REMOVED_BY_AUTHOR) {
                throw new RuntimeException('Database is down');
            }
        });
        $this->telegram->shouldReceive('sendMessage')->once()->andReturn($this->telegramResponse(false));

        $this->runWithNewPhotos(4, 5, 6, 7);

        $this->assertSame([1, 3], $this->givenUpIds());
        $this->assertLogged('error', '2: File failure not counted: RuntimeException: Database is down');
        $this->assertLogged('error', 'Given up photos not reported: Too Many Requests');
    }

    public function test_note_says_how_many_given_up_photos_it_leaves_out(): void
    {
        $this->makePhotosWithoutFile(range(1, 22), 47);
        $this->telegram->shouldReceive('sendMessage')->once()->andReturn($this->telegramResponse(true))
            ->withArgs(fn ($data) => str_contains($data['text'], 'runs: 22')
                && str_contains($data['text'], '/o/20/') && !str_contains($data['text'], '/o/21/')
                && str_ends_with($data['text'], '... and 2 more, see the log'));

        $this->runWithNewPhotos(...range(101, 123));

        $this->assertCount(22, $this->givenUpIds());
    }

    public function test_search_error_does_not_stop_the_photos_already_found(): void
    {
        Carbon::setTestNow('2026-12-23 17:00:00');
        // The queue size query counts distinct pairs, which SQLite can't do
        DB::connection()->setQueryGrammar(new class extends SQLiteGrammar {
            public function compileSelect(Builder $query): string
            {
                return str_replace('"owner", "publish_tags"', '"owner" || "publish_tags"', parent::compileSelect($query));
            }
        });
        $this->search = new RuntimeException("Too Many Requests: https://api.flickr.com/?api_key=flickr-test-key\nbody");
        $this->sizes[1] = $this->photoSizes(1);
        $this->makePhoto(1);

        (new FlickrPhotoController())->process();

        $this->assertSame(FlickrPhotoStatus::PENDING_REVIEW, FlickrPhoto::find(1)->status);
        Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_starts_with($message, 'Flickr photo search error: ')
            && !str_contains($message, 'flickr-test-key') && !str_contains($message, "\n"));
    }

    public function test_api_errors_and_photos_in_review_do_not_count_towards_the_limit(): void
    {
        $this->sizes[1] = 105;
        $this->makePhoto(1);
        $this->sizes[2] = $this->photoSizes(2, ['o', 'h', 'b']);
        $this->makePhoto(2, ['status' => FlickrPhotoStatus::PENDING_REVIEW, 'message_id' => 5, 'publish_tags' => '#лев']);
        $this->telegram->shouldReceive('sendMessage');

        $this->runWithNewPhotos(3, 4, 5);

        $this->assertNull(Cache::get('flickr_photo_file_failures_1'));
        $this->assertNull(Cache::get('flickr_photo_file_failures_2'));
        $this->assertLogged('error', '1: Photo processing failed: RuntimeException: flickr.photos.getSizes: 105');
    }

    public function test_only_flickr_image_addresses_are_downloaded(): void
    {
        $sources = [
            'http://live.staticflickr.com/65535/1_a.jpg',
            'https://live.staticflickr.com.example.com/65535/1_a.jpg',
            'https://example.com/live.staticflickr.com/1_a.jpg',
            'https://user@live.staticflickr.com/65535/1_a.jpg',
            'https://live.staticflickr.com/65535/1_a.php',
            'https://live.staticflickr.com/65535/.htaccess',
            'https://live.staticflickr.com/65535/../1_a.jpg',
            'https://live.staticflickr.com/65535/..\\1_a.jpg',
            "https://live.staticflickr.com/65535/1_a.jpg\n",
            'php://filter/resource=1_a.jpg',
            '/etc/passwd',
            'https://www.flickr.com/photos/o/1/play/720p/secret/',
        ];
        $bad = array_map(fn ($source) => ['width' => 800, 'height' => 600, 'source' => $source], $sources);
        $bad[] = ['width' => '', 'height' => '', 'source' => self::CDN . '1_p.jpg'];
        $bad[] = ['source' => self::CDN . '1_q.jpg'];
        $this->sizes[1] = [...$this->photoSizes(1), ...$bad];
        $this->makePhoto(1);

        $sizes = (new ReflectionMethod(FlickrPhotoController::class, 'loadPhotoSizes'))
            ->invoke(new FlickrPhotoController(), FlickrPhoto::find(1));

        $this->assertSame($this->photoSizes(1), $sizes);
    }

    public function test_file_that_is_not_an_image_is_deleted_and_the_next_size_is_used(): void
    {
        $this->sizes[1] = $this->photoSizes(1);
        File::put($this->cdnPath('1_o.jpg'), '<html>Not found</html>');
        File::put($this->cdnPath('1_h.jpg'), '');
        $this->makePhoto(1);

        (new FlickrPhotoController())->process();

        $this->assertSame('1_b.jpg', FlickrPhoto::find(1)->filename);
        $this->assertFileDoesNotExist(storage_path('app/public/flickr/1_o.jpg'));
        $this->assertFileDoesNotExist(storage_path('app/public/flickr/1_h.jpg'));
    }

    public function test_small_photo_keeps_its_file_after_classification(): void
    {
        $this->sizes[1] = [$this->sizeEntry('1_m.jpg', 240), $this->sizeEntry('1_w.jpg', 400)];
        $this->putImage('1_m.jpg', 240);
        $this->putImage('1_w.jpg', 400);
        $this->makePhoto(1);

        (new FlickrPhotoController())->process();

        $photo = FlickrPhoto::find(1);
        $this->assertSame(FlickrPhotoStatus::PENDING_REVIEW, $photo->status);
        $this->assertSame('lion', $photo->classification[0]['label']);
        $this->assertFileExists($photo->getFilePath());
    }

    public function test_processing_over_http_needs_the_mcp_token(): void
    {
        $this->news->shouldReceive('process')->twice();

        foreach (['/flickr-photo', '/news'] as $uri) {
            $this->getJson($uri)->assertStatus(401);
            $this->getJson($uri, ['Authorization' => 'Bearer photo-filter-test-token'])->assertStatus(401);
            $this->getJson($uri, ['Authorization' => 'Bearer mcp-test-token'])->assertOk();
        }
    }
}

/** Serves https://host/path from $dir/host/path. */
class FakeHttps
{
    public static string $dir;

    /** @var resource */
    public $context;

    /** @var resource|false */
    private $file;

    public function stream_open(string $path): bool
    {
        $this->file = @fopen(self::$dir . '/' . substr($path, strlen('https://')), 'r');

        return $this->file !== false;
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->file, $count);
    }

    public function stream_eof(): bool
    {
        return feof($this->file);
    }

    public function stream_stat(): array|false
    {
        return fstat($this->file);
    }

    public function stream_close(): void
    {
        fclose($this->file);
    }
}
