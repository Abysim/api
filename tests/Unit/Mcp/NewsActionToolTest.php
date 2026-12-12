<?php

namespace Tests\Unit\Mcp;

use App\Http\Controllers\NewsController;
use App\Mcp\Servers\BigCatsServer;
use App\Mcp\Tools\NewsActionTool;
use App\Models\News;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Longman\TelegramBot\Entities\Message;
use Mockery;
use Tests\TestCase;

class NewsActionToolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'telegram.admins' => '42,43']);
        DB::purge('sqlite');
        Schema::create('news', function (Blueprint $t) {
            $t->id();
            $t->integer('status')->default(3);
            $t->timestamps();
            $t->string('language')->default('uk');
            foreach (['title', 'publish_title', 'publish_tags', 'media', 'analysis'] as $c) {
                $t->text($c)->nullable();
            }
            foreach (['is_content_cleaned', 'is_translated', 'is_auto', 'is_deep', 'is_deepest'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->integer('analysis_count')->default(0);
            $t->integer('message_id')->nullable();
            $t->text('link')->nullable();
        });
        Schema::create('ai_usages', function (Blueprint $t) {
            $t->id();
            $t->date('date')->unique();
            $t->unsignedBigInteger('total_tokens')->default(0);
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_presses_the_button_on_the_review_message(): void
    {
        DB::table('news')->insert([
            ['id' => 7, 'message_id' => 555, 'analysis' => null, 'language' => 'uk', 'status' => 3, 'is_translated' => false],
            ['id' => 8, 'message_id' => 556, 'analysis' => 'Так: …', 'language' => 'en', 'status' => 3, 'is_translated' => true],
        ]);
        $controller = Mockery::mock(NewsController::class);
        $this->app->instance(NewsController::class, $controller);
        $controller->shouldReceive('approve')->once()->withArgs(fn (News $n, Message $m) => $n->id === 7
            && $m->getMessageId() === 555 && $m->getChat()->getId() === '42')
            ->andReturnUsing(fn (News $n) => DB::table('news')->where('id', 7)->update(['status' => 5]));
        $controller->shouldReceive('analysis')->once();

        BigCatsServer::tool(NewsActionTool::class, ['id' => 7, 'action' => 'approve'])->assertHasNoErrors()->assertSee('"status":5');
        BigCatsServer::tool(NewsActionTool::class, ['id' => 8, 'action' => 'analysis'])->assertSee('"analysis":"Так: …"');
        // Approved now: the bot shows only Cancel Approval, the admin Publish and Send to Review.
        BigCatsServer::tool(NewsActionTool::class, ['id' => 7, 'action' => 'approve'])->assertHasErrors(['news 7 (status 5): no approve button in this state']);
        BigCatsServer::tool(NewsActionTool::class, ['id' => 7, 'action' => 'translation'])->assertHasErrors();
        // Ukrainian: no Translate button.
        DB::table('news')->where('id', 7)->update(['status' => 3]);
        BigCatsServer::tool(NewsActionTool::class, ['id' => 7, 'action' => 'translate'])->assertHasErrors();
    }

    public function test_sets_title_and_tags_and_validates(): void
    {
        DB::table('news')->insert(['id' => 8]);

        BigCatsServer::tool(NewsActionTool::class, ['id' => 8, 'action' => 'title', 'value' => ' Лев '])->assertSee('"publish_title":"Лев"');
        BigCatsServer::tool(NewsActionTool::class, ['id' => 8, 'action' => 'tags', 'value' => '#лев'])->assertSee('"publish_tags":"#лев"');
        BigCatsServer::tool(NewsActionTool::class, ['id' => 8, 'action' => 'title'])->assertHasErrors();
        BigCatsServer::tool(NewsActionTool::class, ['id' => 8, 'action' => 'delete'])->assertHasErrors();
        BigCatsServer::tool(NewsActionTool::class, ['id' => 9, 'action' => 'approve'])->assertHasErrors(['news 9 not found']);
    }
}
