<?php

namespace Tests\Unit\Mcp;

use App\Mcp\Secrets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class SecretsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.flickr.key' => 'flickr/key+0123456789',
            'database.connections.mysql.password' => 'pa5"w0rd',
            'auth.defaults.passwords' => 'users',
            'broadcasting.connections.pusher.key' => 'leopard',
            'twitter.access_token_url' => 'https://api.twitter.com/oauth/access_token',
            'sanctum.middleware.verify_csrf_token' => 'App\Http\Middleware\VerifyCsrfToken',
        ]);
        Secrets::forget();
    }

    protected function tearDown(): void
    {
        Secrets::forget();
        parent::tearDown();
    }

    public static function masked(): array
    {
        return [
            'form reply' => ['oauth_token=abc-1&oauth_token_secret=xyz2&ok=true', 'oauth_token=<secret>&oauth_token_secret=<secret>&ok=true'],
            'query' => ['GET /x?a=1&client_secret=abc&b=2', 'GET /x?a=1&client_secret=<secret>&b=2'],
            'html query' => ['?a=1&amp;token=abc&amp;b=2', '?a=1&amp;token=<secret>&amp;b=2'],
            'refresh token' => ['refresh_token=abc', 'refresh_token=<secret>'],
            'user and password' => ['git clone https://bob:hunter2@example.com/x.git', 'git clone https://bob:<secret>@example.com/x.git'],
            'the same in JSON' => ['"url":"mysql:\/\/bob:hunter2@db\/x"', '"url":"mysql:\/\/bob:<secret>@db\/x"'],
            'basic header' => ['Authorization: Basic Ym9iOmh1bnRlcjI=', 'Authorization: Basic <secret>'],
            'basic header in JSON' => ['{"Authorization":["Basic Ym9iOmh1bnRlcjI="]}', '{"Authorization":["Basic <secret>"]}'],
            'json' => ['{"client_secret": "a\"b", "x": "y"}', '{"client_secret": "<secret>", "x": "y"}'],
            'json in json' => ['{"body":"{\"token\":\"abc\",\"x\":\"y\"}"}', '{"body":"{\"token\":\"<secret>\",\"x\":\"y\"}"}'],
            'long value' => ['k flickr/key+0123456789', 'k <secret>'],
            'long value in a url' => ['k=flickr%2Fkey%2B0123456789', 'k=<secret>'],
            'long value in json' => ['"flickr\/key+0123456789"', '"<secret>"'],
            'long value in json in json' => ['\"flickr\\\\\/key+0123456789\"', '\"<secret>\"'],
            'short value' => ['using password: pa5"w0rd.', 'using password: <secret>.'],
            'short value in json' => ['{"p":"pa5\"w0rd"}', '{"p":"<secret>"}'],
        ];
    }

    #[DataProvider('masked')]
    public function test_masked(string $text, string $expected): void
    {
        $this->assertSame($expected, Secrets::scrub($text));
    }

    public static function kept(): array
    {
        return [
            ['Basic information about the leopard and other users'],
            ['xpa5"w0rdx is another word'],
            ['at App\Http\Middleware\VerifyCsrfToken->handle()'],
            ['https://example.com:8080/a@b and https://medium.com/@bob/a:b'],
            ['https://example.com/key/token?keyword=lion&author=bob#a=b'],
            ['{"keywords":"lion","tokens":123}'],
            ['mail bob@example.com, 12:30'],
            ['POST https://api.twitter.com/oauth/access_token failed'],
        ];
    }

    #[DataProvider('kept')]
    public function test_ordinary_text_stays(string $text): void
    {
        $this->assertSame($text, Secrets::scrub($text));
    }

    /** In its own process: compiled patterns are kept, and those with JIT don't mind the limit. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_text_that_cannot_be_checked_is_withheld(): void
    {
        ini_set('pcre.jit', '0');
        Secrets::scrub('warm up');
        ini_set('pcre.backtrack_limit', '1');
        $result = Secrets::scrub('?token=abcdef and more');
        ini_set('pcre.backtrack_limit', '1000000');

        $this->assertSame(Secrets::UNCHECKED, $result);
        $this->assertTrue(Secrets::hasPlaceholder($result));
    }

    public function test_long_input_takes_no_time(): void
    {
        $start = microtime(true);
        foreach ([str_repeat('\\', 200000), '{\"token\":\"' . str_repeat('\\', 200000), str_repeat('://a:', 50000), str_repeat('Authorization: ', 20000), str_repeat('"token":"', 20000)] as $text) {
            $this->assertNotSame(Secrets::UNCHECKED, Secrets::scrub($text));
        }
        $this->assertLessThan(5, microtime(true) - $start);
    }

    public function test_the_end_of_a_file_is_cut_after_the_scrub(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'tail');
        // The cut falls in the middle of the key.
        file_put_contents($path, str_repeat("line\n", 100000) . 'k flickr/key+0123456789' . str_repeat('x', 90));
        $tail = Secrets::tail($path, 100);
        unlink($path);

        $this->assertSame('k <secret>' . str_repeat('x', 90), $tail);
    }
}
