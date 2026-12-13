<?php

namespace Tests\Unit\Services\News;

use App\Services\News\NewsTranslationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NewsTranslationQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('news', function (Blueprint $t) {
            $t->id();
            $t->integer('status')->default(3);
            $t->timestamps();
            $t->string('platform')->default('FreeNews');
            $t->string('language')->default('en');
            $t->text('title')->nullable();
            $t->text('publish_title')->nullable();
            foreach (['is_content_cleaned', 'is_translated', 'is_deepest', 'is_auto'] as $c) {
                $t->boolean($c)->default(false);
            }
        });
        Schema::create('jobs', function (Blueprint $t) {
            $t->id();
            $t->text('payload');
        });
    }

    private function news(int $id, array $attributes = []): void
    {
        DB::table('news')->insert($attributes + ['id' => $id, 'title' => "T$id", 'is_content_cleaned' => true]);
    }

    public function test_lists_cleaned_news_still_waiting(): void
    {
        $this->news(1);
        $this->news(2, ['is_translated' => true, 'publish_title' => 'Лев']);
        $this->news(3, ['is_translated' => true, 'is_deepest' => true]);
        $this->news(4, ['is_content_cleaned' => false]);
        $this->news(5, ['language' => 'uk']);
        $this->news(6, ['is_auto' => true]);
        $this->news(7, ['status' => 5]);
        $this->news(8);
        $this->news(9);
        DB::table('jobs')->insert(['payload' => 'O:23:"App\\Jobs\\TranslateNewsJob":1:{s:5:"\0*\0id";i:8;}']);

        $all = app(NewsTranslationService::class)->queue(50);
        $this->assertSame(3, $all['waiting']);
        $this->assertSame([1, 2, 9], array_column($all['items'], 'id'));
        $this->assertSame(['id' => 2, 'title' => 'Лев', 'language' => 'en', 'platform' => 'FreeNews', 'is_translated' => true],
            array_diff_key($all['items'][1], ['created_at' => 1]));

        $first = app(NewsTranslationService::class)->queue(1);
        $this->assertSame(3, $first['waiting']);
        $this->assertSame([1], array_column($first['items'], 'id'));
    }
}
