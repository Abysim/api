<?php

namespace Tests\Unit\Services\News;

use App\Enums\NewsStatus;
use App\Http\Controllers\NewsController;
use App\Models\News;
use App\Services\News\NewsTranslationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Longman\TelegramBot\Entities\Message;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * A translation-QA save with publish: true presses the review bot's ✅Approve / 📤Publish button through
 * NewsReviewKeyboard, on an in-memory SQLite table. Items have no Telegram message (message_id null), so saving them
 * sends nothing to Telegram; NewsController is mocked.
 */
class NewsTranslationPublishTest extends TestCase
{
    private $controller;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'telegram.admins' => '42',
        ]);
        DB::purge('sqlite');
        Schema::create('news', function (Blueprint $t) {
            $t->id();
            $t->integer('status')->default(3);
            $t->timestamps();
            $t->date('date')->nullable();
            foreach (['platform', 'language', 'title', 'content', 'publish_title', 'publish_content', 'publish_tags', 'media',
                'filename', 'link', 'analysis', 'previous_analysis', 'content_hashes'] as $c) {
                $t->text($c)->nullable();
            }
            foreach (['is_content_cleaned', 'is_translated', 'is_auto', 'is_deep', 'is_deepest'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->integer('analysis_count')->default(0);
            $t->integer('message_id')->nullable();
            $t->timestamp('published_at')->nullable();
        });
        Schema::create('ai_usages', function (Blueprint $t) {
            $t->id();
            // Not unique here: on SQLite the model's date cast stores '…00:00:00', so firstOrCreate never finds it.
            $t->date('date');
            $t->integer('total_tokens')->default(0);
            $t->timestamps();
        });
        $row = ['status' => 3, 'language' => 'en', 'publish_title' => 'Lions', 'publish_content' => 'Lions text',
            'link' => 'https://news.example.com/lions', 'is_content_cleaned' => true];
        DB::table('news')->insert([
            ['id' => 1, 'platform' => 'FreeNews'] + $row,
            ['id' => 2, 'platform' => 'article'] + $row,
            ['id' => 3, 'platform' => 'FreeNews', 'status' => 5] + $row,
        ]);

        $this->controller = Mockery::mock(NewsController::class);
        $this->app->instance(NewsController::class, $this->controller);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function save(int $id, array $extra = [], ?string $lock = null): array
    {
        $lock ??= md5((string) DB::table('news')->where('id', $id)->value('publish_content'));

        return (new NewsTranslationService())->update($id, ['title' => 'Леви', 'content' => 'Текст про левів', 'lock' => $lock] + $extra);
    }

    private function sets(NewsStatus $status): \Closure
    {
        return function (News $news) use ($status): void {
            $news->status = $status;
            $news->save();
        };
    }

    public function test_a_save_with_publish_presses_approve_as_the_bot_does(): void
    {
        $this->controller->shouldReceive('approve')->once()->withArgs(
            fn (News $news, Message $message) => $news->id === 1 && $news->publish_title === 'Леви' && $message->getChat()->getId() == 42
        )->andReturnUsing($this->sets(NewsStatus::APPROVED));

        [$status, $body] = $this->save(1, ['publish' => true]);

        $this->assertSame(200, $status);
        $this->assertSame(['action' => 'approve', 'status' => 5, 'ok' => true], $body['published']);
        $this->assertSame(5, (int) DB::table('news')->where('id', 1)->value('status'));
    }

    public function test_an_article_gets_the_publish_button(): void
    {
        $this->controller->shouldReceive('publishArticle')->once()->withArgs(fn (News $news) => $news->id === 2)
            ->andReturnUsing($this->sets(NewsStatus::PUBLISHED));
        $this->controller->shouldNotReceive('approve');

        $this->assertSame(['action' => 'publishArticle', 'status' => 6, 'ok' => true], $this->save(2, ['publish' => true])[1]['published']);
    }

    public function test_nothing_is_pressed_without_publish_or_when_the_save_fails(): void
    {
        $this->controller->shouldNotReceive('approve');
        $this->controller->shouldNotReceive('publishArticle');

        [$status, $body] = $this->save(1);
        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('published', $body);
        $this->assertArrayNotHasKey('published', $this->save(1, ['publish' => false])[1]);

        $this->assertSame(409, $this->save(1, ['publish' => true], str_repeat('0', 32))[0]);
        $this->assertSame(3, (int) DB::table('news')->where('id', 1)->value('status'));
    }

    public function test_no_button_outside_review(): void
    {
        $this->controller->shouldNotReceive('approve');

        $this->assertSame(
            ['action' => null, 'status' => 5, 'ok' => false, 'error' => 'the item is not in review (status 5): saved, not published'],
            $this->save(3, ['publish' => true])[1]['published']
        );
    }

    public function test_no_press_while_a_job_processes_the_item(): void
    {
        $this->controller->shouldNotReceive('approve');
        DB::table('news')->where('id', 1)->update(['status' => 10]);

        [$status, $body] = $this->save(1, ['publish' => true]);
        $this->assertSame(200, $status);
        $this->assertSame(['action' => null, 'status' => 10, 'ok' => false,
            'error' => 'the item is not in review (status 10): saved, not published'], $body['published']);
    }

    public function test_a_capped_run_is_saved_but_not_published(): void
    {
        $this->controller->shouldNotReceive('approve');

        [$status, $body] = $this->save(1, ['publish' => true, 'outcome' => 'capped']);
        $this->assertSame(200, $status);
        $this->assertFalse($body['published']['ok']);
        $this->assertStringContainsString('outcome capped', $body['published']['error']);
        $this->assertSame('Текст про левів', DB::table('news')->where('id', 1)->value('publish_content'));
        $this->assertSame(3, (int) DB::table('news')->where('id', 1)->value('status'));
    }

    public function test_a_failed_press_is_reported_and_the_save_stands(): void
    {
        $this->controller->shouldReceive('publishArticle')->once()->andReturnNull();
        $this->controller->shouldReceive('approve')->once()->andThrow(new RuntimeException('BigCats is down'));

        $this->assertSame(['action' => 'publishArticle', 'status' => 3, 'ok' => false, 'error' => 'the status did not change'],
            $this->save(2, ['publish' => true])[1]['published']);

        [$status, $body] = $this->save(1, ['publish' => true]);
        $this->assertSame(200, $status);
        $this->assertSame(['action' => 'approve', 'status' => 3, 'ok' => false, 'error' => 'BigCats is down'], $body['published']);
        $this->assertSame('Текст про левів', DB::table('news')->where('id', 1)->value('publish_content'));
    }
}
