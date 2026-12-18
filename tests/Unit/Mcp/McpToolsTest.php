<?php

namespace Tests\Unit\Mcp;

use App\Mcp\Servers\BigCatsServer;
use App\Mcp\Tools\NewsApplyTool;
use App\Mcp\Tools\NewsCleanTool;
use App\Mcp\Tools\NewsClearOldTool;
use App\Mcp\Tools\NewsFollowupTool;
use App\Mcp\Tools\NewsItemTool;
use App\Mcp\Tools\NewsQueueTool;
use App\Mcp\Tools\NewsTranslationGetTool;
use App\Mcp\Tools\NewsTranslationQueueTool;
use App\Mcp\Tools\NewsTranslationSaveTool;
use App\Mcp\Tools\NewsUndoTool;
use App\Mcp\Tools\PhotoApplyTool;
use App\Mcp\Tools\PhotoFollowupTool;
use App\Mcp\Tools\PhotoGoneTool;
use App\Mcp\Tools\PhotoQueueTool;
use App\Mcp\Tools\PhotoUndoTool;
use App\Services\Flickr\PhotoFilterService;
use App\Services\News\NewsFilterService;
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

    public function test_empty_or_null_arguments_count_as_absent(): void
    {
        $this->photos->shouldReceive('queue')->once()->with(50, 0, false)->andReturn(['queue' => []]);
        $this->photos->shouldReceive('sheet')->once()->with(['queue' => []], [])->andReturn('photos in review: 0');

        BigCatsServer::tool(PhotoQueueTool::class, ['gone' => '', 'limit' => null])->assertHasNoErrors()->assertSee('photos in review: 0');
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

    public function test_news_filter_tools_validate_and_default_to_dry_runs(): void
    {
        $filter = Mockery::mock(NewsFilterService::class);
        $this->app->instance(NewsFilterService::class, $filter);
        $filter->shouldReceive('pendingSize')->andReturn([0, 0], [NewsFilterService::MAX_SHEET_PENDING + 1, 10], [5, NewsFilterService::MAX_SHEET_BYTES + 1]);
        $filter->shouldReceive('dump')->once()->andReturn(['pending' => [], 'recent' => []]);
        $filter->shouldReceive('sheet')->once()->with(['pending' => [], 'recent' => []], 40, 0)->andReturn("pending: 0\n");
        $filter->shouldReceive('apply')->once()
            ->with('r1', ['decisions' => [7 => ['to' => 9, 'step' => 'offtopic', 'reason' => 'pets']]], false)
            ->andReturn(['applied' => false, 'lines' => ['#7 would go to 9: pets']]);
        $filter->shouldReceive('clearOld')->once()->with(7, 'r1', false)->andReturn(['applied' => false, 'lines' => ['older than 7 days'], 'ids' => [5]]);
        $filter->shouldReceive('clearOld')->once()->with(10, 'r1', true)->andReturn(['applied' => true, 'lines' => ['updated: 1'], 'ids' => [5]]);
        $notes = Mockery::mock(\App\Mcp\McpNotifier::class);
        $notes->shouldReceive('applied')->once()->with('news_clear_old', 'r1', ['updated: 1'], \App\Mcp\McpNotifier::NEWS);
        $this->app->instance(\App\Mcp\McpNotifier::class, $notes);
        $filter->shouldReceive('undo')->once()->with('r1', [3], false)->andReturn(null);
        $filter->shouldReceive('followup')->once()->with(null)->andReturn("run r1\n");
        $filter->shouldReceive('item')->once()->with(8)->andReturn(['id' => 8, 'title' => 'Рись']);

        BigCatsServer::tool(NewsQueueTool::class)->assertSee('pending: 0');
        BigCatsServer::tool(NewsQueueTool::class, ['limit' => 101])->assertHasErrors();
        BigCatsServer::tool(NewsQueueTool::class)->assertHasErrors(['901 pending items (0.0 MB of text), more than one sheet can hold (900 items, 5.0 MB): run news_clear_old first']);
        BigCatsServer::tool(NewsQueueTool::class)->assertHasErrors(['5 pending items (5.0 MB of text), more than one sheet can hold (900 items, 5.0 MB): run news_clear_old first']);
        BigCatsServer::tool(NewsApplyTool::class, ['run' => 'r1', 'decisions' => ['7' => ['to' => 9, 'step' => 'offtopic', 'reason' => ' pets ']]])
            ->assertSee('would go to 9');
        BigCatsServer::tool(NewsApplyTool::class, ['run' => 'r1', 'decisions' => ['7' => ['to' => 5, 'step' => 'x', 'reason' => 'x']]])->assertHasErrors();
        BigCatsServer::tool(NewsApplyTool::class, ['run' => 'r1', 'decisions' => ['x' => ['to' => 4, 'step' => 'ad', 'reason' => 'x']]])
            ->assertHasErrors(['decisions: "x" is not a news id']);
        BigCatsServer::tool(NewsApplyTool::class, ['run' => 'r1', 'decisions' => ["7\n" => ['to' => 4, 'step' => 'ad', 'reason' => 'x']]])->assertHasErrors();
        BigCatsServer::tool(PhotoApplyTool::class, ['run' => 'r1', 'decisions' => ["7\n" => ['to' => 4, 'step' => 'gone', 'reason' => 'x']]])->assertHasErrors();
        BigCatsServer::tool(NewsClearOldTool::class, ['run' => 'r1'])->assertSee('older than 7 days')->assertSee('"ids":[5]');
        BigCatsServer::tool(NewsClearOldTool::class, ['run' => 'r1', 'days' => 10, 'apply' => true])->assertSee('updated: 1');
        BigCatsServer::tool(NewsClearOldTool::class, ['run' => 'r1', 'days' => 6])->assertHasErrors();
        BigCatsServer::tool(NewsClearOldTool::class, [])->assertHasErrors();
        BigCatsServer::tool(NewsUndoTool::class, ['run' => 'r1', 'ids' => [3, 3]])->assertHasErrors(['no run file r1']);
        BigCatsServer::tool(NewsUndoTool::class, ['run' => 'r1', 'ids' => range(1, 11)])->assertHasErrors();
        BigCatsServer::tool(NewsApplyTool::class, ['run' => 'r1', 'decisions' => array_fill_keys(range(1, 21), ['to' => 4, 'step' => 'ad', 'reason' => 'x'])])->assertHasErrors();
        BigCatsServer::tool(NewsFollowupTool::class)->assertSee('run r1');
        BigCatsServer::tool(NewsItemTool::class, ['id' => 8])->assertSee('"title":"Рись"');
    }

    public function test_news_clean(): void
    {
        $filter = Mockery::mock(NewsFilterService::class);
        $this->app->instance(NewsFilterService::class, $filter);
        $filter->shouldReceive('clean')->once()->with([7], false)->andReturn(['applied' => false, 'lines' => ['#7 would be cleaned | T']]);

        BigCatsServer::tool(NewsCleanTool::class, ['run' => 'r1', 'ids' => [7]])->assertHasNoErrors()->assertSee('#7 would be cleaned');
        BigCatsServer::tool(NewsCleanTool::class, ['run' => 'r1', 'ids' => range(1, 21)])->assertHasErrors();
        BigCatsServer::tool(NewsCleanTool::class, ['ids' => [7]])->assertHasErrors();
    }

    public function test_news_translation_queue(): void
    {
        $this->news->shouldReceive('queue')->once()->with(50)->andReturn(['waiting' => 1, 'items' => [['id' => 5, 'title' => 'Лев']]]);
        $this->news->shouldReceive('queue')->once()->with(3)->andReturn(['waiting' => 0, 'items' => []]);

        BigCatsServer::tool(NewsTranslationQueueTool::class, [])->assertHasNoErrors()->assertSee('"title":"Лев"');
        BigCatsServer::tool(NewsTranslationQueueTool::class, ['limit' => 3])->assertSee('"waiting":0');
        BigCatsServer::tool(NewsTranslationQueueTool::class, ['limit' => 101])->assertHasErrors();
    }

    public function test_news_get_and_save(): void
    {
        $this->news->shouldReceive('show')->with(5)->andReturn(['id' => 5, 'lock' => str_repeat('a', 32)]);
        $this->news->shouldReceive('show')->with(6)->andReturn(null);
        $this->news->shouldReceive('show')->with(7)->andReturn(['publish_title' => 'Лев']);
        $this->news->shouldReceive('update')->once()
            ->with(5, ['id' => 5, 'title' => 'T', 'content' => 'C', 'lock' => str_repeat('b', 32)], ['via' => 'mcp'], true)
            ->andReturn([409, ['error' => 'optimistic lock failed']]);

        BigCatsServer::tool(NewsTranslationGetTool::class, ['id' => 5])->assertHasNoErrors()->assertSee(str_repeat('a', 32));
        BigCatsServer::tool(NewsTranslationGetTool::class, ['id' => 7])->assertSee('"publish_title":"Лев"');
        BigCatsServer::tool(NewsTranslationGetTool::class, ['id' => 6])->assertHasErrors(['news 6 not found']);
        BigCatsServer::tool(NewsTranslationSaveTool::class, ['id' => 5, 'title' => ' T ', 'content' => "C\n", 'lock' => str_repeat('b', 32), 'outcome' => ''])
            ->assertHasErrors();
    }

    public function test_news_save_passes_publish_and_returns_its_result(): void
    {
        $this->news->shouldReceive('update')->once()
            ->with(5, ['id' => 5, 'title' => 'T', 'content' => 'C', 'lock' => str_repeat('b', 32), 'publish' => true], ['via' => 'mcp'], true)
            ->andReturn([200, ['ok' => true, 'id' => 5, 'published' => ['action' => 'approve', 'status' => 5, 'ok' => true]]]);

        BigCatsServer::tool(NewsTranslationSaveTool::class, ['id' => 5, 'title' => 'T', 'content' => 'C', 'lock' => str_repeat('b', 32), 'publish' => true])
            ->assertHasNoErrors()->assertSee('"action":"approve"');
    }
}
