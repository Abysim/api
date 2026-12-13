<?php

namespace Tests\Unit\Services\News;

use App\Services\News\NewsTranslationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NewsTranslationBackupTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('news', function (Blueprint $t) {
            $t->id();
            $t->integer('status')->default(5);
            $t->timestamps();
            foreach (['title', 'content', 'publish_title', 'publish_content'] as $c) {
                $t->text($c)->nullable();
            }
            foreach (['is_translated', 'is_deep', 'is_deepest', 'is_auto'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->integer('analysis_count')->default(0);
            $t->integer('message_id')->nullable();
        });
        $this->storage = sys_get_temp_dir() . '/translation-backup-test-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function save(int $id, bool $backup): array
    {
        $lock = md5((string) DB::table('news')->where('id', $id)->value('publish_content'));

        return (new NewsTranslationService())->update($id, ['title' => 'Новий', 'content' => 'Новий текст', 'lock' => $lock], [], $backup);
    }

    public function test_backs_up_only_an_existing_translation_and_only_when_asked(): void
    {
        DB::table('news')->insert([
            ['id' => 1, 'publish_title' => 'Старий', 'publish_content' => 'Старий переклад', 'is_translated' => true],
            ['id' => 2, 'publish_title' => 'Original', 'publish_content' => 'Original text', 'is_translated' => false],
            ['id' => 3, 'publish_title' => 'Старий', 'publish_content' => 'Старий переклад', 'is_translated' => true],
        ]);
        File::ensureDirectoryExists("{$this->storage}/app/translation-backup");
        touch($stale = "{$this->storage}/app/translation-backup/9-20260101-000000.json", time() - 31 * 86400);

        $this->assertSame(200, $this->save(1, true)[0]);
        $this->assertSame(200, $this->save(2, true)[0]);
        $this->assertSame(200, $this->save(3, false)[0]);

        $files = glob("{$this->storage}/app/translation-backup/*.json");
        $this->assertCount(1, $files);
        $this->assertStringStartsWith("{$this->storage}/app/translation-backup/1-", $files[0]);
        $this->assertSame(['Старий', 'Старий переклад'], array_values(array_intersect_key(
            json_decode(file_get_contents($files[0]), true), ['publish_title' => 1, 'publish_content' => 1])));
        $this->assertFileDoesNotExist($stale);
        $this->assertSame('Новий текст', DB::table('news')->where('id', 1)->value('publish_content'));
    }
}
