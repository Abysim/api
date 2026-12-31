<?php

namespace Tests\Unit\Console;

use App\Http\Controllers\FlickrPhotoController;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Mockery;
use Tests\TestCase;

/**
 * A photo goes out every hour it is due, also while the previous hour's news loading still runs.
 */
class PhotoPublishScheduleTest extends TestCase
{
    public function test_publishing_is_scheduled_apart_from_and_before_the_news_loading(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())->values();
        $position = fn (string $command) => $events->search(
            fn (Event $event) => (bool) preg_match('/artisan\S* ' . preg_quote($command, '/') . '$/', (string) $event->command)
        );
        $publish = $position('flickr-photo:publish');
        $process = $position('flickr-photo');

        $this->assertNotFalse($publish);
        $this->assertNotFalse($process);
        $this->assertLessThan($process, $publish);

        $this->assertSame('0 * * * *', $events[$publish]->expression);
        $this->assertFalse($events[$publish]->runInBackground, 'flickr-photo must start only after the photo is out');
        $this->assertFalse($events[$publish]->withoutOverlapping);

        $this->assertSame('0 * * * *', $events[$process]->expression);
        $this->assertTrue($events[$process]->withoutOverlapping);
    }

    public function test_only_the_publishing_command_publishes(): void
    {
        $controller = Mockery::mock(FlickrPhotoController::class);
        $controller->shouldReceive('publishNext')->once();
        $controller->shouldReceive('process')->once()->with(false);
        $this->app->instance(FlickrPhotoController::class, $controller);

        $this->artisan('flickr-photo:publish')->assertSuccessful();
        $this->artisan('flickr-photo')->assertSuccessful();
    }
}
