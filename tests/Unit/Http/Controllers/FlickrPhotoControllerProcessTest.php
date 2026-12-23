<?php

namespace Tests\Unit\Http\Controllers;

use App\Enums\FlickrPhotoStatus;
use App\Http\Controllers\FlickrPhotoController;
use App\Http\Controllers\NewsController;
use App\Models\FlickrPhoto;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use JeroenG\Flickr\FlickrLaravelFacade;
use Longman\TelegramBot\Entities\Message;
use Longman\TelegramBot\Entities\ServerResponse;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Runs the hourly flickr-photo processing on an in-memory SQLite table. Photo sizes are files in a temporary
 * folder; a size whose file isn't there fails in fopen() just as a 403 from live.staticflickr.com does.
 * Photos have a perceptual_hash, because the duplicate query is MySQL-only (BIT_COUNT, ^).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class FlickrPhotoControllerProcessTest extends TestCase
{
    private const MESSAGE_ID = 777;

    private string $dir;

    /** @var array<int, array[]|RuntimeException> */
    private array $sizes = [];

    private $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        // Before LOAD_TIME, so that no photo search runs
        Carbon::setTestNow('2026-12-23 10:00:00');

        $this->dir = sys_get_temp_dir() . '/flickr-process-' . uniqid();
        File::makeDirectory($this->dir . '/flickr', 0755, true);
        $this->app->useStoragePath($this->dir . '/storage');

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'filesystems.default' => 'local',
            'filesystems.disks.local.root' => $this->dir . '/storage/app',
            'telegram.admins' => '1',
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

        $news = Mockery::mock(NewsController::class);
        $news->shouldReceive('process');
        $this->app->instance(NewsController::class, $news);

        $message = Mockery::mock(Message::class);
        $message->shouldReceive('getMessageId')->andReturn(self::MESSAGE_ID);
        $response = Mockery::mock(ServerResponse::class);
        $response->shouldReceive('isOk')->andReturn(true);
        $response->shouldReceive('getResult')->andReturn($message);
        $this->telegram = Mockery::mock('alias:Longman\TelegramBot\Request');
        $this->telegram->shouldReceive('sendPhoto')->andReturn($response)->byDefault();
        $this->telegram->shouldReceive('editMessageReplyMarkup')->andReturn($response)->byDefault();

        FlickrLaravelFacade::shouldReceive('request')->andReturnUsing(function (string $method, array $params) {
            $this->assertSame('flickr.photos.getSizes', $method);
            $sizes = $this->sizes[$params['photo_id']];
            if ($sizes instanceof RuntimeException) {
                throw $sizes;
            }

            return new class($sizes) {
                public array $sizes;

                public function __construct(array $sizes)
                {
                    $this->sizes = ['size' => $sizes];
                }

                public function getStatus(): string
                {
                    return 'ok';
                }
            };
        });

        Log::spy();
    }

    protected function tearDown(): void
    {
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
            $source = "{$this->dir}/flickr/{$id}_{$suffix}.jpg";
            if (!in_array($suffix, $unavailable)) {
                File::put($source, "$id $suffix");
            }
            $sizes[] = ['width' => $width, 'height' => intdiv($width * 2, 3), 'source' => $source];
        }

        return $sizes;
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
        $this->assertSame("{$this->dir}/flickr/1_o.jpg", $photo->source_url);
        $this->assertSame(FlickrPhotoStatus::PENDING_REVIEW, $photo->status);
    }

    public function test_next_size_is_used_when_original_is_unavailable(): void
    {
        $this->sizes[1] = $this->photoSizes(1, ['o']);
        $this->makePhoto(1);

        (new FlickrPhotoController())->process();

        $photo = FlickrPhoto::find(1);
        $this->assertSame('1_h.jpg', $photo->filename);
        $this->assertSame("{$this->dir}/flickr/1_h.jpg", $photo->source_url);
        $this->assertSame('1 h', File::get($photo->getFilePath()));
        $this->assertSame("{$this->dir}/flickr/1_z.jpg", $photo->thumbnail_url);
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
        $this->assertLogged('error', '1: Photo processing failed: Flickr is down');
        $this->assertSame(FlickrPhotoStatus::PENDING_REVIEW, FlickrPhoto::find(2)->status);
    }

    public function test_publishing_check_keeps_the_address_of_the_stored_size(): void
    {
        $this->sizes[1] = $this->photoSizes(1, ['o']);
        $photo = $this->makePhoto(1, [
            'status' => FlickrPhotoStatus::APPROVED,
            'filename' => '1_h.jpg',
            'source_url' => "{$this->dir}/flickr/1_h.jpg",
            'classification' => [['label' => 'lion', 'score' => 0.9]],
        ]);

        $error = (new ReflectionMethod(FlickrPhotoController::class, 'checkPhotoFile'))
            ->invoke(new FlickrPhotoController(), $photo);

        $this->assertNull($error);
        $this->assertSame("{$this->dir}/flickr/1_h.jpg", $photo->source_url);
        $this->assertSame("{$this->dir}/flickr/1_z.jpg", $photo->thumbnail_url);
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
}
