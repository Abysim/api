<?php

namespace Tests\Unit\Mcp;

use App\Mcp\Servers\BigCatsServer;
use App\Mcp\Tools\NewsTranslationGetTool;
use App\Mcp\Tools\NewsTranslationSaveTool;
use App\Mcp\Tools\PhotoApplyTool;
use App\Mcp\Tools\PhotoFollowupTool;
use App\Mcp\Tools\PhotoGoneTool;
use App\Mcp\Tools\PhotoQueueTool;
use App\Mcp\Tools\PhotoUndoTool;
use App\Services\Flickr\PhotoFilterService;
use App\Services\News\NewsTranslationService;
use Mockery;
use Tests\TestCase;

class McpToolsTest extends TestCase
{
    private $photos;
    private $news;

    protected function setUp(): void
    {
        parent::setUp();
        $this->photos = Mockery::mock(PhotoFilterService::class);
        $this->news = Mockery::mock(NewsTranslationService::class);
        $this->app->instance(PhotoFilterService::class, $this->photos);
        $this->app->instance(NewsTranslationService::class, $this->news);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_queue_returns_the_sheet_by_default(): void
    {
        $dump = ['queue' => []];
        $this->photos->shouldReceive('queue')->once()->with(10, 0, true)->andReturn($dump);
        $this->photos->shouldReceive('sheet')->once()->with($dump, [55455551889 => 1])->andReturn("photos in review: 0\n");

        BigCatsServer::tool(PhotoQueueTool::class, ['limit' => 10, 'fresh' => true, 'gone' => '55455551889:1'])
            ->assertOk()->assertHasNoErrors()->assertSee('photos in review: 0');
    }

    public function test_queue_rejects_a_too_big_batch(): void
    {
        $this->photos->shouldNotReceive('queue');

        BigCatsServer::tool(PhotoQueueTool::class, ['limit' => 500])->assertHasErrors();
    }

    public function test_gone_takes_a_list_of_ids_up_to_50(): void
    {
        $this->photos->shouldReceive('gone')->once()->with(50, 0, [1, 2])->andReturn(['gone' => []]);

        $this->photos->shouldReceive('gone')->once()->with(50, 0, [])->andReturn(['gone' => []]);

        BigCatsServer::tool(PhotoGoneTool::class, ['ids' => [1, 2]])->assertHasNoErrors();
        BigCatsServer::tool(PhotoGoneTool::class, ['ids' => []])->assertHasNoErrors();
        BigCatsServer::tool(PhotoGoneTool::class, ['ids' => range(1, 51)])->assertHasErrors();
    }

    public function test_apply_is_a_dry_run_by_default_and_validates(): void
    {
        $this->photos->shouldReceive('apply')->once()
            ->with('r1', ['decisions' => [55455551889 => ['to' => 7, 'step' => 'gone', 'reason' => 'deleted']]], false)
            ->andReturn(['applied' => false, 'lines' => ['#55455551889 would go to 7: deleted']]);

        BigCatsServer::tool(PhotoApplyTool::class, ['run' => 'r1', 'decisions' => ['55455551889' => ['to' => 7, 'step' => 'gone', 'reason' => 'deleted']]])
            ->assertHasNoErrors()->assertSee('would go to 7');
        BigCatsServer::tool(PhotoApplyTool::class, ['run' => 'r1', 'decisions' => ['1' => ['to' => 5, 'step' => 'x', 'reason' => 'x']]])
            ->assertHasErrors();
        BigCatsServer::tool(PhotoApplyTool::class, ['run' => 'r1', 'titles' => ['1' => ['tags' => 'лев']]])->assertHasErrors();
        BigCatsServer::tool(PhotoApplyTool::class, ['run' => 'r1', 'titles' => ['x' => ['title' => 'Лев']]])->assertHasErrors(['titles: "x" is not a photo id']);
    }

    public function test_undo_and_followup_report_a_missing_run(): void
    {
        $this->photos->shouldReceive('undo')->once()->with('r1', [5], false)->andReturn(null);
        $this->photos->shouldReceive('followup')->once()->with(null)->andReturn(null);

        BigCatsServer::tool(PhotoUndoTool::class, ['run' => 'r1', 'ids' => [5, 5]])->assertHasErrors(['no run file r1']);
        BigCatsServer::tool(PhotoFollowupTool::class)->assertHasErrors(['no run file yet']);
        BigCatsServer::tool(PhotoUndoTool::class, ['run' => 'r1', 'ids' => range(1, 11)])->assertHasErrors();
    }

    public function test_news_get_and_save(): void
    {
        $this->news->shouldReceive('show')->with(5)->andReturn(['id' => 5, 'lock' => str_repeat('a', 32)]);
        $this->news->shouldReceive('show')->with(6)->andReturn(null);
        $this->news->shouldReceive('show')->with(7)->andReturn(['publish_title' => 'Лев']);
        $this->news->shouldReceive('update')->once()
            ->with(5, ['id' => 5, 'title' => 'T', 'content' => 'C', 'lock' => str_repeat('b', 32), 'outcome' => null], ['via' => 'mcp'])
            ->andReturn([409, ['error' => 'optimistic lock failed']]);

        BigCatsServer::tool(NewsTranslationGetTool::class, ['id' => 5])->assertHasNoErrors()->assertSee(str_repeat('a', 32));
        BigCatsServer::tool(NewsTranslationGetTool::class, ['id' => 7])->assertSee('"publish_title":"Лев"');
        BigCatsServer::tool(NewsTranslationGetTool::class, ['id' => 6])->assertHasErrors(['news 6 not found']);
        BigCatsServer::tool(NewsTranslationSaveTool::class, ['id' => 5, 'title' => ' T ', 'content' => "C\n", 'lock' => str_repeat('b', 32), 'outcome' => ''])
            ->assertHasErrors();
    }
}
