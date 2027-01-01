<?php

namespace Tests\Unit\Logging;

use App\Mcp\Secrets;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class LogFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/log-file-' . bin2hex(random_bytes(4));
        config(['services.flickr.key' => 'flickr-key-0123456789']);
        Secrets::forget();
    }

    protected function tearDown(): void
    {
        Secrets::forget();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    #[TestWith(['single'])]
    #[TestWith(['daily'])]
    public function test_no_secret_reaches_the_file(string $channel): void
    {
        config(["logging.channels.$channel.path" => "$this->dir/laravel.log"]);
        $error = new RuntimeException('cURL error 28 for https://api.telegram.org/bot7123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw/sendMessage');

        Log::channel($channel)->error('Request failed: ' . $error->getMessage());
        Log::channel($channel)->warning('Failed', ['exception' => $error, 'url' => 'https://api.flickr.com/?api_key=x1&k=flickr-key-0123456789']);
        report_to($channel, $error);
        Log::channel($channel)->info('5: Updating news');

        $log = implode('', array_map(fn ($f) => $f->getContents(), File::files($this->dir)));
        $this->assertStringNotContainsString('AAHdqTcv', $log);
        $this->assertStringNotContainsString('flickr-key', $log);
        $this->assertGreaterThanOrEqual(3, substr_count($log, 'bot<secret>/sendMessage'));
        $this->assertStringContainsString('.INFO: 5: Updating news', $log);
        $this->assertMatchesRegularExpression('/^\[\d{4}-\d\d-\d\S+\] \[\d+\] \w+\.ERROR: Request failed/', $log);
        $this->assertStringEndsWith("\n", $log);
    }

    public function test_a_cut_reply_masks_nothing_of_the_next_lines(): void
    {
        config(['logging.channels.single.path' => "$this->dir/laravel.log"]);

        Log::channel('single')->error('HTTP request returned status code 400: {"error":"invalid","token":"abcdefghijklmnopq (truncated...)', ['exception' => new RuntimeException('x')]);
        Log::channel('single')->error('In a string: {\"token\":\"abcdefghijklmnopq (truncated...)');
        Log::channel('single')->info('second line');

        $log = file_get_contents("$this->dir/laravel.log");
        $this->assertStringNotContainsString('abcdefgh', $log);
        $this->assertStringContainsString('LogFileTest.php', $log);
        $this->assertMatchesRegularExpression('/\n\[\d{4}-[^\n]+INFO: second line/', $log);
    }

    /** In its own process: compiled patterns are kept, and those with JIT don't mind the limit. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_line_that_cannot_be_checked_keeps_its_time_and_level(): void
    {
        config(['logging.channels.single.path' => "$this->dir/laravel.log"]);
        ini_set('pcre.jit', '0');
        Log::channel('single')->info('start');
        ini_set('pcre.backtrack_limit', '1');
        Log::channel('single')->error('?token=abcdef', ['a' => 'b']);
        ini_set('pcre.backtrack_limit', '1000000');

        $line = explode("\n", File::get("$this->dir/laravel.log"))[1];
        $this->assertStringContainsString('.ERROR: ' . Secrets::UNCHECKED, $line);
        $this->assertStringNotContainsString('abcdef', $line);
    }
}

/** As the exception handler logs what it reports. */
function report_to(string $channel, \Throwable $e): void
{
    Log::channel($channel)->error($e->getMessage(), ['exception' => $e]);
}
