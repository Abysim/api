<?php

namespace Tests\Unit\Mcp;

use App\Http\Controllers\FlickrPhotoController;
use App\Http\Controllers\NewsController;
use App\Jobs\NewsJob;
use App\Mcp\McpNotifier;
use App\Mcp\Servers\BigCatsServer;
use App\Mcp\Tools\AdminStatsTool;
use App\Mcp\Tools\BotCommandTool;
use App\Mcp\Tools\NewsActionTool;
use App\Mcp\Tools\NewsEditTool;
use App\Mcp\Tools\NewsReadTool;
use App\Mcp\Tools\PhotoActionTool;
use App\Mcp\Tools\PhotoListTool;
use App\Models\FlickrPhoto;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Longman\TelegramBot\Entities\Message;
use Mockery;
use Tests\TestCase;

class McpAdminToolsTest extends TestCase
{
    private $notes;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'telegram.admins' => '42']);
        DB::purge('sqlite');
        Schema::create('news', function (Blueprint $t) {
            $t->id();
            $t->integer('status')->default(3);
            $t->timestamps();
            $t->date('date')->nullable();
            foreach (['platform', 'external_id', 'author', 'language', 'title', 'content', 'publish_title', 'publish_content', 'publish_tags',
                'media', 'source', 'link', 'analysis', 'published_url', 'original_title', 'original_content'] as $c) {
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
        Schema::create('flickr_photos', function (Blueprint $t) {
            $t->id();
            $t->integer('status')->default(3);
            $t->timestamps();
            foreach (['title', 'description', 'tags', 'publish_title', 'publish_tags', 'owner_username', 'source_url'] as $c) {
                $t->text($c)->nullable();
            }
            $t->integer('message_id')->nullable();
            $t->timestamp('published_at')->nullable();
        });
        Schema::create('daily_stats', function (Blueprint $t) {
            $t->id();
            $t->date('date')->unique();
            foreach (['fetch_raw_http', 'fetch_jina', 'fetch_scrapedo', 'fetch_scraperapi'] as $c) {
                $t->unsignedInteger($c)->default(0);
            }
            $t->timestamps();
        });
        Schema::create('excluded_tags', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->timestamps();
        });
        $this->notes = Mockery::mock(McpNotifier::class);
        $this->app->instance(McpNotifier::class, $this->notes);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_news_list_and_one_item(): void
    {
        DB::table('news')->insert([
            ['id' => 1, 'status' => 3, 'publish_title' => 'Лев у Кенії', 'publish_tags' => '#лев'],
            ['id' => 2, 'status' => 3, 'publish_title' => 'Тигр', 'publish_tags' => '#тигр'],
            ['id' => 3, 'status' => 5, 'publish_title' => 'Лев 100%', 'publish_tags' => null],
        ]);

        BigCatsServer::tool(NewsReadTool::class, [])->assertSee('"total":2');
        BigCatsServer::tool(NewsReadTool::class, ['search' => 'Кенії'])->assertSee('"total":1')->assertSee('Лев у Кенії');
        BigCatsServer::tool(NewsReadTool::class, ['status' => 5, 'search' => 'Лев 1'])->assertSee('"total":1');
        BigCatsServer::tool(NewsReadTool::class, ['id' => 2])->assertSee('"publish_title":"Тигр"')->assertSee('"is_deepest":false');
        BigCatsServer::tool(NewsReadTool::class, ['id' => 9])->assertHasErrors(['news 9 not found']);
    }

    public function test_news_edit_and_create(): void
    {
        $this->notes->shouldReceive('applied')->twice();
        DB::table('news')->insert(['id' => 1, 'publish_title' => 'Old', 'language' => 'uk']);

        BigCatsServer::tool(NewsEditTool::class, ['id' => 1, 'publish_title' => 'Новий', 'is_deepest' => true, 'status' => 5])
            ->assertSee('"publish_title":"Новий"')->assertSee('"is_deepest":true')->assertSee('"status":3');
        BigCatsServer::tool(NewsEditTool::class, ['id' => 1])->assertHasErrors(['no field to change']);
        BigCatsServer::tool(NewsEditTool::class, ['publish_title' => 'Стаття', 'publish_content' => 'Текст', 'external_id' => 'x1'])
            ->assertSee('"platform":"article"')->assertSee('"status":3');
        $this->assertSame('x1', DB::table('news')->where('id', 2)->value('external_id'));
        BigCatsServer::tool(NewsEditTool::class, ['id' => 1, 'publish_title' => str_repeat('a', 256)])->assertHasErrors();
        BigCatsServer::tool(NewsEditTool::class, ['publish_title' => 'x', 'status' => 77])->assertHasErrors();
    }

    public function test_news_restore_and_delete_record(): void
    {
        $this->notes->shouldReceive('applied')->twice();
        DB::table('news')->insert([['id' => 1, 'status' => 4], ['id' => 2, 'status' => 4]]);
        $controller = Mockery::mock(NewsController::class);
        $this->app->instance(NewsController::class, $controller);
        $controller->shouldReceive('restore')->once()->andReturn('queued');

        BigCatsServer::tool(NewsActionTool::class, ['id' => 1, 'action' => 'restore'])->assertSee('"result":"queued"');
        BigCatsServer::tool(NewsActionTool::class, ['id' => 2, 'action' => 'delete_record'])->assertSee('"deleted":true');
        $this->assertNull(DB::table('news')->find(2));
    }

    public function test_photo_actions(): void
    {
        $this->notes->shouldReceive('applied')->times(5);
        DB::table('flickr_photos')->insert([
            ['id' => 5, 'title' => 'Lion', 'publish_title' => 'Лев', 'tags' => '["lion"]', 'description' => 'd', 'message_id' => 77],
            ['id' => 6, 'title' => 'Lion', 'publish_title' => 'Лев у траві', 'tags' => '["lion"]', 'description' => 'd', 'message_id' => null],
        ]);
        $controller = Mockery::mock(FlickrPhotoController::class);
        $this->app->instance(FlickrPhotoController::class, $controller);
        $controller->shouldReceive('approve')->once()->withArgs(fn (FlickrPhoto $p, Message $m) => $p->id === 5
            && $m->getMessageId() === 77 && $m->getChat()->getId() === '42')
            ->andReturnUsing(fn () => DB::table('flickr_photos')->where('id', 5)->update(['status' => 5]));

        BigCatsServer::tool(PhotoActionTool::class, ['id' => 5, 'action' => 'approve'])->assertSee('"status":5');
        BigCatsServer::tool(PhotoActionTool::class, ['id' => 5, 'action' => 'original'])->assertSee('"title":"Lion"');
        BigCatsServer::tool(PhotoActionTool::class, ['id' => 6, 'action' => 'find_replace', 'search' => 'у траві', 'value' => 'в савані'])
            ->assertSee('"publish_title":"Лев в савані"');
        BigCatsServer::tool(PhotoActionTool::class, ['id' => 6, 'action' => 'find_replace', 'search' => 'тигр'])->assertHasErrors(['No matches found']);
        BigCatsServer::tool(PhotoActionTool::class, ['id' => 6, 'action' => 'tags', 'value' => '#лев'])->assertSee('"publish_tags":"#лев"');
        BigCatsServer::tool(PhotoActionTool::class, ['id' => 6, 'action' => 'reset_title'])->assertSee('"publish_title":"Lion"');
        BigCatsServer::tool(PhotoActionTool::class, ['id' => 6, 'action' => 'clear_title'])->assertSee('"publish_title":null');
        BigCatsServer::tool(PhotoActionTool::class, ['id' => 9, 'action' => 'approve'])->assertHasErrors(['photo 9 not found']);
    }

    public function test_photo_list(): void
    {
        DB::table('flickr_photos')->insert([
            ['id' => 1, 'status' => 3, 'publish_title' => 'Лев', 'owner_username' => 'ann'],
            ['id' => 2, 'status' => 5, 'publish_title' => 'Тигр', 'owner_username' => 'bob'],
        ]);

        BigCatsServer::tool(PhotoListTool::class, [])->assertSee('"total":1')->assertSee('"owner_username":"ann"');
        BigCatsServer::tool(PhotoListTool::class, ['status' => 5, 'search' => 'bob'])->assertSee('"publish_title":"Тигр"');
    }

    public function test_admin_stats_reads_the_dashboard(): void
    {
        DB::table('news')->insert([['id' => 1, 'status' => 3, 'created_at' => now()], ['id' => 2, 'status' => 6, 'created_at' => now()]]);

        BigCatsServer::tool(AdminStatsTool::class, [])->assertHasNoErrors()
            ->assertSee('"News Articles"')->assertSee('{"label":"Pending Review","value":"1"}')->assertSee('"News Daily Trend"');
    }

    public function test_bot_commands(): void
    {
        Bus::fake();
        $this->notes->shouldReceive('applied')->times(3);

        BigCatsServer::tool(BotCommandTool::class, ['command' => 'excludetag', 'args' => 'Zoo  CAPTIVE'])->assertSee('excluded: zoo captive');
        BigCatsServer::tool(BotCommandTool::class, ['command' => 'deleteexcludedtag', 'args' => 'Zoo'])->assertSee('removed: Zoo');
        BigCatsServer::tool(BotCommandTool::class, ['command' => 'showexcludedtags'])->assertSee('captive');
        BigCatsServer::tool(BotCommandTool::class, ['command' => 'news', 'args' => '1 1 uk'])->assertSee('news job queued');
        Bus::assertDispatched(NewsJob::class);
        BigCatsServer::tool(BotCommandTool::class, ['command' => 'start'])->assertHasErrors();
    }
}
