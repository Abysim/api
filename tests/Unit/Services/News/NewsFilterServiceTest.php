<?php

namespace Tests\Unit\Services\News;

use App\Enums\NewsStatus;
use App\Http\Controllers\NewsController;
use App\Models\News;
use App\Services\News\NewsFilterService;
use App\Jobs\CleanNewsContentJob;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class NewsFilterServiceTest extends TestCase
{
    private string $storage;
    private $controller;
    private NewsFilterService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('news', function (Blueprint $t) {
            $t->id();
            $t->integer('status')->default(3);
            $t->timestamps();
            $t->date('date')->nullable();
            foreach (['platform', 'language', 'species', 'source', 'link', 'title', 'publish_title', 'content', 'publish_content'] as $c) {
                $t->text($c)->nullable();
            }
            foreach (['is_translated', 'is_content_cleaned', 'is_auto'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->integer('message_id')->nullable();
        });
        Schema::create('jobs', fn (Blueprint $t) => $t->longText('payload'));

        $this->storage = sys_get_temp_dir() . '/news-filter-test-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($this->storage);
        $this->controller = Mockery::mock(NewsController::class);
        $this->service = new NewsFilterService($this->controller);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        Mockery::close();
        parent::tearDown();
    }

    public function test_clean_does_what_the_button_does(): void
    {
        Bus::fake();
        $this->news(1, ['language' => 'en']);
        $this->news(2, ['language' => 'en', 'is_translated' => true, 'publish_title' => 'Лев']);
        $this->news(3, ['is_content_cleaned' => true]);
        $this->news(4, ['status' => 5]);
        $this->news(5, ['status' => 10]);

        $dry = $this->service->clean([1, 2, 3, 4, 5, 99], false);
        $this->assertFalse($dry['applied']);
        $this->assertSame([
            '#1 would be cleaned | news 1',
            '#2 would be cleaned, then translated again | Лев',
            '#3 skipped (already cleaned)',
            '#4 skipped (status 5: no Clean button)',
            '#5 skipped (status 10: no Clean button)',
            '#99 not found',
        ], $dry['lines']);
        Bus::assertNothingDispatched();

        $done = $this->service->clean([1, 2, 3], true);
        $this->assertTrue($done['applied']);
        $this->assertSame('#1 cleaning queued | news 1', $done['lines'][0]);
        Bus::assertDispatchedTimes(CleanNewsContentJob::class, 2);
    }

    private function news(int $id, array $attrs = []): void
    {
        DB::table('news')->insert($attrs + ['id' => $id, 'status' => 3, 'title' => "news $id", 'created_at' => now(), 'updated_at' => now()]);
    }

    private function setStatus(NewsStatus $status): \Closure
    {
        return function (News $model) use ($status) {
            $model->status = $status;
            $model->saveQuietly();
        };
    }

    public function test_apply_declines_only_pending_unpicked_items_and_records_them(): void
    {
        $this->news(1);
        $this->news(2, ['is_auto' => true]);
        $this->news(3, ['status' => 5]);
        $this->news(4);
        DB::table('jobs')->insert(['payload' => 'x i:4; y']);
        $this->news(5);
        $this->controller->shouldReceive('offtopic')->once()->andReturnUsing($this->setStatus(NewsStatus::REJECTED_AS_OFF_TOPIC));
        $this->controller->shouldReceive('decline')->never();
        $decisions = array_fill_keys([1, 2, 3, 4], ['to' => 9, 'step' => 'offtopic', 'reason' => 'not a cat']);

        $dry = $this->service->apply('r1', ['decisions' => $decisions, 'kept' => [5]], false);
        $this->assertContains('#1 would go to 9: not a cat', $dry['lines']);
        $this->assertFileDoesNotExist("{$this->storage}/app/news-filter/r1.json");

        $done = $this->service->apply('r1', ['decisions' => $decisions, 'kept' => [5, 99]], true);
        $this->assertSame([
            '#1 -> status 9, review message deleted',
            '#2 skipped (picked by the user: cleaned, translated or a job queued)',
            '#3 skipped (status 5)',
            '#4 skipped (picked by the user: cleaned, translated or a job queued)',
            'run file: 1 decisions, 1 kept; not kept (missing or declined): 99',
            'still pending: 3',
        ], $done['lines']);
        $file = json_decode(file_get_contents("{$this->storage}/app/news-filter/r1.json"), true);
        $this->assertSame([1], array_keys($file['decisions']));
        $this->assertSame([5], $file['kept']);
    }

    public function test_clear_old_skips_picked_items_and_undo_sets_both_kinds_back(): void
    {
        $this->news(1, ['created_at' => now()->subDays(10), 'message_id' => 11]);
        $this->news(2, ['created_at' => now()->subDays(10), 'is_translated' => true]);
        $this->news(3);
        $this->news(4);

        $dry = $this->service->clearOld(7, 'r2', false);
        $this->assertSame(['older than 7 days (created before ' . now()->subDays(7)->toDateTimeString() . '): 2, picked by the user and left: 1 (2)'], $dry['lines']);
        $this->assertSame([1], $dry['ids']);
        $this->assertFalse($dry['applied']);
        $this->assertSame(NewsStatus::PENDING_REVIEW, News::find(1)->status);

        $this->assertSame(['applied' => true, 'ids' => [1]], array_intersect_key($this->service->clearOld(7, 'r2', true), ['applied' => 1, 'ids' => 1]));
        $this->assertSame(NewsStatus::REJECTED_MANUALLY, News::find(1)->status);
        $this->assertSame(NewsStatus::PENDING_REVIEW, News::find(2)->status);

        $this->controller->shouldReceive('decline')->once()->andReturnUsing($this->setStatus(NewsStatus::REJECTED_MANUALLY));
        $this->service->apply('r2', ['decisions' => [4 => ['to' => 4, 'step' => 'ad', 'reason' => 'ad']]], true);
        $this->controller->shouldReceive('restore')->once()->andReturnUsing(function (News $model) {
            $this->setStatus(NewsStatus::PENDING_REVIEW)($model);

            return true;
        });

        $this->assertSame(['#1 would go back to pending (cleared as old)', '#4 would go back to review', '#3 not in run r2'],
            $this->service->undo('r2', [1, 4, 3], false)['lines']);
        $this->assertSame(['#1 -> status 3', '#4 -> status 3'], $this->service->undo('r2', [1, 4], true)['lines']);
        $this->assertSame(['#4 not in run r2'], $this->service->undo('r2', [4], true)['lines']);
        $this->assertNull($this->service->undo('missing', [1], false));
    }

    public function test_undo_keeps_failed_restores_in_the_run_file(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->news($id);
        }
        $this->news(4, ['created_at' => now()->subDays(10)]);
        $this->controller->shouldReceive('decline')->times(3)->andReturnUsing($this->setStatus(NewsStatus::REJECTED_MANUALLY));
        $this->service->apply('r3', ['decisions' => array_fill_keys([1, 2, 3], ['to' => 4, 'step' => null, 'reason' => null])], true);
        $this->service->clearOld(7, 'r3', true);
        $this->controller->shouldReceive('restore')->andReturnUsing(fn (News $m) => match ($m->id) {
            1 => false,
            2 => 'queued',
            3 => throw new \RuntimeException('telegram down'),
        });

        $this->assertSame([
            '#1 not restored (status 4; the review message could not be sent), kept in the run file',
            '#2 media reload queued; it returns to review when the job finishes (status 4). Kept in the run file: check it later and undo again if it fell back to 4',
            '#3 error: telegram down',
            '#3 not restored (status 4; the review message could not be sent), kept in the run file',
            '#4 old-item clear not undone (no review message; restore it from the bot)',
        ], $this->service->undo('r3', [1, 2, 3, 4], true)['lines']);
        $file = json_decode(file_get_contents("{$this->storage}/app/news-filter/r3.json"), true);
        $this->assertSame([1, 2, 3], array_keys($file['decisions']));
        $this->assertSame(['to' => 4, 'step' => '', 'reason' => ''], $file['decisions'][1]);
        $this->assertArrayNotHasKey('undone', $file);
    }

    public function test_a_failed_requests_address_comes_back_without_the_bot_token(): void
    {
        $this->news(1);
        $fail = function (News $model) {
            $this->setStatus(NewsStatus::REJECTED_MANUALLY)($model);
            throw new \RuntimeException('cURL error 28 for https://api.telegram.org/bot123456:ABCdefGHIjklMNOpqrSTUvwxYZ0123456789/deleteMessage');
        };
        $this->controller->shouldReceive('decline')->once()->andReturnUsing($fail);
        $this->controller->shouldReceive('restore')->once()->andReturnUsing($fail);

        $lines = implode("\n", $this->service->apply('r9', ['decisions' => [1 => ['to' => 4, 'step' => null, 'reason' => null]]], true)['lines']);
        $lines .= implode("\n", $this->service->undo('r9', [1], true)['lines']);

        $this->assertSame(2, substr_count($lines, '#1 error: cURL error 28'));
        $this->assertStringNotContainsString('ABCdef', $lines);
    }

    public function test_followup_groups_a_runs_items(): void
    {
        $this->news(1, ['status' => 4]);
        $this->news(2, ['status' => 5]);
        $this->news(3, ['status' => 3]);
        $this->news(4, ['status' => 3]);
        File::ensureDirectoryExists("{$this->storage}/app/news-filter");
        file_put_contents("{$this->storage}/app/news-filter/2026-12-12-1000.json", json_encode([
            'run' => '2026-12-12-1000', 'decisions' => ['3' => ['to' => 4, 'step' => 'ad', 'reason' => 'x']], 'kept' => [1, 2],
            'undone' => ['4' => ['to' => 4, 'step' => 'zoo', 'reason' => 'x', 'undone_at' => '2026-12-12 11:00:00']],
        ]));

        $text = $this->service->followup(null);

        $this->assertStringContainsString("kept, user rejected: 1\n#1 status 4", $text);
        $this->assertStringContainsString("kept, user approved or translating: 1\n#2 status 5", $text);
        $this->assertStringContainsString("declined by the skill, reversed by user: 2\n#3 status 3 (ad) | news 3\n#4 status 3 (zoo) | news 4", $text);
        $this->assertNull($this->service->followup('nope'));
    }
}
