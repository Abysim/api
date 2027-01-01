<?php

namespace Tests\Unit\Mcp;

use App\Http\Controllers\FlickrPhotoController;
use App\Http\Controllers\NewsController;
use App\Jobs\NewsJob;
use App\Mcp\McpNotifier;
use App\Mcp\Secrets;
use App\Mcp\Servers\BigCatsServer;
use App\Mcp\Tools\AdminStatsTool;
use App\Mcp\Tools\ArtisanTool;
use App\Mcp\Tools\DeployTool;
use App\Mcp\Tools\LogsTool;
use App\Mcp\Tools\QueueJobsTool;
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
        $this->notes->shouldReceive('applied')->times(3);
        DB::table('news')->insert(['id' => 1, 'publish_title' => 'Old', 'language' => 'uk', 'analysis' => 'a',
            'media' => 'https://api.telegram.org/file/bot123:ABC-def/photos/x.jpg']);

        BigCatsServer::tool(NewsEditTool::class, ['id' => 1, 'publish_title' => 'Новий', 'is_deepest' => true, 'status' => 5])
            ->assertSee('"publish_title":"Новий"')->assertSee('"is_deepest":true')->assertSee('"status":3');
        BigCatsServer::tool(NewsEditTool::class, ['id' => 1])->assertHasErrors(['no field to change']);
        BigCatsServer::tool(NewsEditTool::class, ['id' => 1, 'analysis' => ' '])->assertSee('"analysis":null')
            ->assertSee('api.telegram.org/file/bot<secret>/photos/x.jpg')->assertDontSee('123:ABC');
        BigCatsServer::tool(NewsEditTool::class, ['id' => 1, 'date' => ''])->assertHasErrors();
        BigCatsServer::tool(NewsEditTool::class, ['publish_title' => 'Стаття', 'publish_content' => 'Текст'])->assertHasErrors();
        BigCatsServer::tool(NewsEditTool::class, ['publish_title' => 'Стаття', 'publish_content' => 'Текст', 'external_id' => 'x1',
            'link' => 'https://bigcats.org.ua/x', 'source' => 'bigcats'])
            ->assertSee('"platform":"article"')->assertSee('"status":3');
        $this->assertSame('x1', DB::table('news')->where('id', 2)->value('external_id'));
        BigCatsServer::tool(NewsEditTool::class, ['id' => 1, 'publish_title' => str_repeat('a', 256)])->assertHasErrors();
        BigCatsServer::tool(NewsEditTool::class, ['publish_title' => 'x', 'status' => 77])->assertHasErrors();
    }

    public function test_news_restore_and_delete_record(): void
    {
        $this->notes->shouldReceive('applied')->once()->with('news_action', null, ['news #1 restore']);
        // The deleted item's note still names its review post, read before the delete.
        $this->notes->shouldReceive('item')->once()->with('news_action', 'news #2 deleted', 88);
        DB::table('news')->insert([['id' => 1, 'status' => 4, 'message_id' => null], ['id' => 2, 'status' => 4, 'message_id' => 88]]);
        $controller = Mockery::mock(NewsController::class);
        $this->app->instance(NewsController::class, $controller);
        $controller->shouldReceive('restore')->once()->andReturn('queued');

        BigCatsServer::tool(NewsActionTool::class, ['id' => 1, 'action' => 'restore'])->assertSee('"result":"queued"');
        BigCatsServer::tool(NewsActionTool::class, ['id' => 2, 'action' => 'delete_record'])->assertSee('"deleted":true');
        $this->assertNull(DB::table('news')->find(2));
    }

    public function test_photo_actions(): void
    {
        // Photo 5 has a review post: its note replies to it. Photo 6 has none: plain notes.
        $this->notes->shouldReceive('item')->once()->with('photo_action', 'photo #5 approve', 77);
        $this->notes->shouldReceive('applied')->times(4)->with('photo_action', null, Mockery::type('array'));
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
        // Approved now: Cancel Approval and Send to Review, no Approve.
        BigCatsServer::tool(PhotoActionTool::class, ['id' => 5, 'action' => 'approve'])->assertHasErrors(['photo 5 (status 5): no approve button in this state']);
        BigCatsServer::tool(PhotoActionTool::class, ['id' => 6, 'action' => 'cancel'])->assertHasErrors();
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

    private function jobArgs(NewsJob $job): array
    {
        $r = new \ReflectionObject($job);

        return array_map(fn ($p) => $r->getProperty($p)->getValue($job), ['load', 'force', 'lang']);
    }

    public function test_queue_jobs(): void
    {
        $this->notes->shouldReceive('applied')->once();
        Schema::create('jobs', function (Blueprint $t) {
            $t->id();
            $t->string('queue')->default('default');
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at')->default(0);
            $t->unsignedInteger('created_at')->default(0);
        });
        Schema::create('failed_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->unique();
            $t->longText('payload');
            $t->longText('exception');
            $t->timestamp('failed_at')->useCurrent();
        });
        $payload = json_encode(['displayName' => 'App\\Jobs\\TranslateNewsJob', 'data' => ['command' => 'O:24:"App\\Jobs\\TranslateNewsJob":1:{s:2:"id";i:42;}']]);
        DB::table('jobs')->insert(['id' => 3, 'payload' => $payload]);
        DB::table('failed_jobs')->insert(['uuid' => '0b3a1f5e-8c1d-4c55-9a8f-2f4d7b1e6a90', 'payload' => $payload, 'exception' => "RuntimeException: boom\n#0 trace"]);

        BigCatsServer::tool(QueueJobsTool::class, ['action' => 'list'])->assertSee('"item_id":42')->assertSee('TranslateNewsJob');
        BigCatsServer::tool(QueueJobsTool::class, ['action' => 'failed'])->assertSee('"untrusted_error":"RuntimeException: boom"');
        BigCatsServer::tool(QueueJobsTool::class, ['action' => 'delete', 'id' => 3])->assertSee('job 3 deleted');
        BigCatsServer::tool(QueueJobsTool::class, ['action' => 'retry', 'uuid' => 'all'])->assertHasErrors();
    }

    public function test_logs_mask_secrets(): void
    {
        $dir = sys_get_temp_dir() . '/mcp-logs-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($dir);
        @mkdir("$dir/logs", 0777, true);
        file_put_contents("$dir/logs/laravel-2026-12-12.log", implode("\n", [
            '[2026-12-12 10:00:00] local.INFO: 5: Updating news',
            '[2026-12-12 10:01:00] local.INFO: Request:{"handle":"a","secret":"s3cr3t"}',
            '[2026-12-12 10:02:00] local.INFO: url https://api.telegram.org/file/bot123:ABC/x.jpg',
        ]) . "\n");

        BigCatsServer::tool(LogsTool::class, [])->assertSee('"file":"laravel-2026-12-12.log"');
        BigCatsServer::tool(LogsTool::class, ['file' => 'laravel-2026-12-12.log', 'lines' => 2])
            ->assertSee('"untrusted_log_text":')->assertSee('\\"secret\\":\\"<secret>\\"')->assertSee('bot<secret>/x.jpg')
            ->assertDontSee('Updating news')->assertDontSee('s3cr3t');
        BigCatsServer::tool(LogsTool::class, ['file' => 'laravel-2026-12-12.log', 'grep' => 'Updating'])->assertSee('Updating news');
        BigCatsServer::tool(LogsTool::class, ['file' => '../.env'])->assertHasErrors();
        array_map('unlink', glob("$dir/logs/*"));
        rmdir("$dir/logs");
        rmdir($dir);
    }

    public function test_artisan_reads_output_and_refuses_other_commands(): void
    {
        $dir = sys_get_temp_dir() . '/mcp-artisan-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($dir);
        @mkdir("$dir/app/mcp-artisan", 0777, true);
        file_put_contents("$dir/app/mcp-artisan/20261212-100000-abcdef.log", "Done.\n");

        BigCatsServer::tool(ArtisanTool::class, ['output' => '20261212-100000-abcdef'])->assertSee('"running":false')->assertSee('Done.');
        BigCatsServer::tool(ArtisanTool::class, ['command' => 'migrate:fresh'])->assertHasErrors();
        BigCatsServer::tool(ArtisanTool::class, ['output' => '../../.env'])->assertHasErrors();
        array_map('unlink', glob("$dir/app/mcp-artisan/*"));
        rmdir("$dir/app/mcp-artisan");
        rmdir("$dir/app");
        rmdir($dir);
    }

    public function test_artisan_refuses_env_in_every_spelling_and_starts_nothing(): void
    {
        $dir = sys_get_temp_dir() . '/mcp-artisan-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($dir);
        $this->notes->shouldNotReceive('applied');

        foreach ([
            '--env=testing' => '--env=testing',
            '--env testing' => '--env',
            '--env' => '--env',
            '--env=' => '--env=',
            '-v --env=testing' => '--env=testing',
            '--detect -- --env=testing' => '--env=testing',
            "--dry-run\t--env  local" => '--env',
        ] as $args => $token) {
            BigCatsServer::tool(ArtisanTool::class, ['command' => 'flickr-photo:hash-backfill', 'args' => $args])
                ->assertHasErrors(["the global option --env is refused ($token): it makes artisan load another .env file, with another configuration and database. Nothing was started; run the command without it."]);
        }
        $this->assertDirectoryDoesNotExist("$dir/app/mcp-artisan");
    }

    public function test_artisan_lets_other_options_through(): void
    {
        foreach ([[], ['-q'], ['-v', '-vvv', '-n', '--ansi', '--no-ansi', '-h', '-V'], ['--detect', '--dry-run', '--threshold=5'],
            ['--since=2026-12-01', '--delay=5'], ['1', '1', 'uk', '0'], ['--since=--env=testing'], ['--environment=testing'], ['-env']] as $tokens) {
            $this->assertNull(ArtisanTool::refusedOption($tokens), implode(' ', $tokens));
        }
        $this->assertSame('--env', ArtisanTool::refusedOption(['-v', '--env', 'testing']));
        $this->assertSame('--env=x', ArtisanTool::refusedOption(['--', '--env=x']));

        // A real start, with --help so the command itself does nothing.
        $dir = sys_get_temp_dir() . '/mcp-artisan-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($dir);
        $this->notes->shouldReceive('applied')->once();
        $response = BigCatsServer::tool(ArtisanTool::class, ['command' => 'flickr-photo:thumbnails', 'args' => '--help --no-ansi -n']);
        $response->assertSee('"run":');
        [$pidFile] = glob("$dir/app/mcp-artisan/*.pid");
        $pid = (int) file_get_contents($pidFile);
        for ($i = 0; $i < 100 && $pid > 0 && posix_kill($pid, 0); $i++) {
            usleep(100000);
        }
        $this->assertSame('flickr-photo:thumbnails', file_get_contents(substr($pidFile, 0, -4) . '.cmd'));
        array_map('unlink', glob("$dir/app/mcp-artisan/*"));
        rmdir("$dir/app/mcp-artisan");
        rmdir("$dir/app");
        rmdir($dir);
    }

    public function test_artisan_stops_a_run_and_refuses_a_second_live_one(): void
    {
        $dir = sys_get_temp_dir() . '/mcp-artisan-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($dir);
        @mkdir("$dir/app/mcp-artisan", 0777, true);
        $run = '20261212-100000-abcdef';
        // Stands in for a running `php artisan news`: both are in its command line.
        $proc = proc_open([PHP_BINARY, '-r', 'sleep(30);', base_path('artisan'), 'news'], [], $pipes);
        file_put_contents("$dir/app/mcp-artisan/$run.log", "Loading\n");
        file_put_contents("$dir/app/mcp-artisan/$run.pid", (string) proc_get_status($proc)['pid']);
        file_put_contents("$dir/app/mcp-artisan/$run.cmd", 'news');
        $this->notes->shouldReceive('applied')->once();

        BigCatsServer::tool(ArtisanTool::class, ['output' => $run])->assertSee('"running":true')->assertSee('"untrusted_output":"Loading');
        BigCatsServer::tool(ArtisanTool::class, ['command' => 'news'])->assertHasErrors(["news is still running as run $run: read its output, or stop it first"]);
        BigCatsServer::tool(ArtisanTool::class, ['stop' => $run])->assertSee("run $run stopped");
        for ($i = 0; $i < 50 && proc_get_status($proc)['running']; $i++) {
            usleep(100000);
        }
        BigCatsServer::tool(ArtisanTool::class, ['output' => $run])->assertSee('"running":false');
        BigCatsServer::tool(ArtisanTool::class, ['stop' => $run])->assertSee("run $run is not running");
        proc_close($proc);
        array_map('unlink', glob("$dir/app/mcp-artisan/*"));
        rmdir("$dir/app/mcp-artisan");
        rmdir("$dir/app");
        rmdir($dir);
    }

    public function test_a_reused_pid_is_neither_reported_as_the_run_nor_stopped(): void
    {
        $dir = sys_get_temp_dir() . '/mcp-artisan-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($dir);
        @mkdir("$dir/app/mcp-artisan", 0777, true);
        @mkdir("$dir/app/deploy/runs", 0777, true);
        $run = '20261212-100000-abcdef';
        // The run has ended and its pid went to a queue worker.
        $proc = proc_open([PHP_BINARY, '-r', 'sleep(30);', base_path('artisan'), 'queue:work'], [], $pipes);
        $pid = (string) proc_get_status($proc)['pid'];
        file_put_contents("$dir/app/mcp-artisan/$run.log", "Done\n");
        file_put_contents("$dir/app/mcp-artisan/$run.pid", $pid);
        file_put_contents("$dir/app/mcp-artisan/$run.cmd", 'news');
        file_put_contents("$dir/app/deploy/runs/$run.log", "Deployed.\n");
        file_put_contents("$dir/app/deploy/runs/$run.pid", $pid);
        $this->notes->shouldNotReceive('applied');

        BigCatsServer::tool(ArtisanTool::class, ['output' => $run])->assertSee('"running":false');
        BigCatsServer::tool(ArtisanTool::class, ['stop' => $run])->assertSee("run $run is not running");
        BigCatsServer::tool(DeployTool::class, ['output' => $run])->assertSee('"running":false');
        $this->assertTrue(proc_get_status($proc)['running']);

        proc_terminate($proc);
        proc_close($proc);
        \Illuminate\Support\Facades\File::deleteDirectory($dir);
    }

    public function test_a_log_search_sees_the_line_as_it_is_shown(): void
    {
        config(['services.flickr.key' => 'flickr-key-0123456789abcdef']);
        Secrets::forget();
        $dir = sys_get_temp_dir() . '/mcp-logs-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($dir);
        @mkdir("$dir/logs", 0777, true);
        $file = 'laravel-2026-12-12.log';
        // The key stands across the 2000 characters that are shown of a line.
        $lines = ['first ' . str_repeat('x', 1985) . ' flickr-key-0123456789abcdef end'];
        // More than two of the blocks it is read in, with a line longer than a block.
        for ($i = 0; $i < 2000; $i++) {
            $lines[] = "line $i " . str_repeat('лев ', 150);
        }
        $lines[] = 'long ' . str_repeat('y', 1500000);
        $lines[] = 'last';
        file_put_contents("$dir/logs/$file", implode("\n", $lines) . "\n");
        $read = function (array $args) use ($file) {
            $text = (new \ReflectionMethod(LogsTool::class, 'lastLines'))
                ->invoke(new LogsTool(), storage_path("logs/$file"), $args['lines'] ?? 200, $args['grep'] ?? null);

            return $text;
        };

        $this->assertSame([], $read(['grep' => 'flickr-key-0']));
        $this->assertSame([], $read(['grep' => '0123456789abcdef end']));
        $found = $read(['grep' => 'first']);
        $this->assertCount(1, $found);
        $this->assertStringNotContainsString('flickr', $found[0]);
        $this->assertSame($found, $read(['grep' => '<secret>']));
        $this->assertSame($found, $read(['grep' => ' <sec']));

        $all = $read(['lines' => 5000]);
        $this->assertCount(2003, $all);
        $this->assertStringStartsWith('first', $all[0]);
        $this->assertStringStartsWith('line 0 ', $all[1]);
        $this->assertStringStartsWith('long yyy', $all[2001]);
        $this->assertSame('last', $all[2002]);
        $this->assertSame(['last'], $read(['lines' => 1]));
        $this->assertStringStartsWith('line 1999 ', $read(['lines' => 1, 'grep' => 'line'])[0]);
        $this->assertCount(11, $read(['grep' => 'line 199']));

        \Illuminate\Support\Facades\File::deleteDirectory($dir);
        Secrets::forget();
    }

    public function test_only_outside_images_and_published_items(): void
    {
        DB::table('news')->insert([
            ['id' => 5, 'status' => 3, 'media' => 'https://x.example/a.jpg', 'published_url' => null],
            ['id' => 6, 'status' => 3, 'media' => null, 'published_url' => 'https://bigcats.org.ua/news/1'],
        ]);

        foreach (['http://127.0.0.1/a.jpg', 'http://localhost:8080/a.jpg', 'http://169.254.169.254/latest', '/etc/passwd', 'storage/app/a.jpg'] as $value) {
            BigCatsServer::tool(NewsActionTool::class, ['id' => 5, 'action' => 'image', 'value' => $value])
                ->assertHasErrors(['image must be an http(s) address on a public host']);
            BigCatsServer::tool(NewsEditTool::class, ['id' => 5, 'media' => $value])
                ->assertHasErrors(['media must be an http(s) address on a public host']);
        }
        $this->assertSame('https://x.example/a.jpg', DB::table('news')->where('id', 5)->value('media'));

        $available = new \ReflectionMethod(NewsActionTool::class, 'available');
        $this->assertNotContains('republish', $available->invoke(new NewsActionTool(), \App\Models\News::find(5)));
        $this->assertContains('republish', $available->invoke(new NewsActionTool(), \App\Models\News::find(6)));
        DB::table('news')->where('id', 5)->update(['status' => 6]);
        $this->assertContains('republish', $available->invoke(new NewsActionTool(), \App\Models\News::find(5)));
    }

    public function test_secrets_are_replaced_and_never_written_back(): void
    {
        config(['scraper.scraper_key' => 'sk_live_ABCDEF123456']);
        \App\Mcp\Secrets::forget();
        $line = 'GET https://api.scraperapi.com/?url=x&k=sk_live_ABCDEF123456 failed; '
            . 'https:\\/\\/api.telegram.org\\/bot7123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw\\/getMe';

        $this->assertSame('GET https://api.scraperapi.com/?url=x&k=<secret> failed; https:\\/\\/api.telegram.org\\/bot<secret>\\/getMe', \App\Mcp\Secrets::scrub($line));
        $this->assertSame('u=<secret>', \App\Mcp\Secrets::scrub('u=' . rawurlencode('sk_live_ABCDEF123456')));
        DB::table('news')->insert(['id' => 5, 'status' => 3, 'media' => 'https://x/a.jpg']);
        BigCatsServer::tool(NewsActionTool::class, ['id' => 5, 'action' => 'image', 'value' => 'https://api.telegram.org/file/bot<secret>/p.jpg'])->assertHasErrors(['The value field format is invalid.']);
        BigCatsServer::tool(NewsEditTool::class, ['id' => 5, 'media' => 'https://api.telegram.org/file/bot<token>/p.jpg'])->assertHasErrors(['The media field format is invalid.']);
        $this->assertSame('https://x/a.jpg', DB::table('news')->where('id', 5)->value('media'));
        \App\Mcp\Secrets::forget();
    }

    public function test_bot_commands(): void
    {
        Bus::fake();
        $this->notes->shouldReceive('applied')->times(3);

        BigCatsServer::tool(BotCommandTool::class, ['command' => 'excludetag', 'args' => 'Zoo  CAPTIVE'])->assertSee('excluded: zoo captive');
        BigCatsServer::tool(BotCommandTool::class, ['command' => 'deleteexcludedtag', 'args' => 'Zoo'])->assertSee('removed: Zoo');
        BigCatsServer::tool(BotCommandTool::class, ['command' => 'showexcludedtags'])->assertSee('captive');
        BigCatsServer::tool(BotCommandTool::class, ['command' => 'news', 'args' => '1 0  uk'])->assertSee('news job queued');
        Bus::assertDispatched(NewsJob::class, fn (NewsJob $job) => $this->jobArgs($job) === [true, false, 'uk']);
        BigCatsServer::tool(BotCommandTool::class, ['command' => 'start'])->assertHasErrors();
    }
}
