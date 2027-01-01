<?php

namespace Tests\Unit\Helpers;

use App\Helpers\FileHelper;
use App\Helpers\PrivateAddressException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;
use Throwable;

/** Limits on what is fetched from outside, against PHP's own web server where a real transfer is needed. */
class OutsideRequestTest extends TestCase
{
    private const ROUTER = <<<'PHP'
        <?php
        switch ($_SERVER['REQUEST_URI']) {
            case '/packed-long':
                // 60 MB of zeros in about 60 KB
                header('Content-Encoding: gzip');
                echo gzencode(str_repeat("\0", 60 << 20), 9);
                break;
            case '/packed':
                header('Content-Encoding: gzip');
                echo gzencode(str_repeat('a', 900000));
                break;
            case '/long':
                echo str_repeat('a', 1100000);
                break;
            case '/broken':
                header('Location: http://a:b:c/', true, 302);
                break;
            case '/inside':
                header('Location: ' . str_replace('/inside', '/packed', "http://{$_SERVER['HTTP_HOST']}/inside"), true, 302);
                break;
        }
        PHP;

    /** @var resource|null */
    private $server;
    private string $url;
    private string $router;

    protected function setUp(): void
    {
        parent::setUp();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->router = tempnam(sys_get_temp_dir(), 'router');
        file_put_contents($this->router, self::ROUTER);
        $this->server = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', '-S', $address, $this->router], [2 => ['file', '/dev/null', 'w'], 1 => ['file', '/dev/null', 'w']], $pipes);
        $this->url = "http://$address";
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', (int) substr($address, 10)); $i++) {
            usleep(100000);
        }
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        unlink($this->router);
        parent::tearDown();
    }

    private function fetch(string $path): string|Throwable
    {
        try {
            return FileHelper::request(20, 1000000)->withOptions(['proxy' => ''])->get($this->url . $path)->body();
        } catch (Throwable $e) {
            return $e;
        }
    }

    public function test_a_reply_is_read_up_to_the_limit_unpacked(): void
    {
        $this->assertSame(900000, strlen($this->fetch('/packed')));

        $before = memory_get_usage();
        memory_reset_peak_usage();
        foreach (['/long', '/packed-long'] as $path) {
            $error = $this->fetch($path);
            $this->assertInstanceOf(Throwable::class, $error, $path);
            $this->assertStringContainsString('cURL error 23', $error->getMessage());
        }
        $this->assertLessThan(10 << 20, memory_get_peak_usage() - $before);
    }

    public function test_a_redirect_into_a_private_network_is_not_followed(): void
    {
        $this->assertInstanceOf(PrivateAddressException::class, $this->fetch('/inside'));
        // A site's broken redirect isn't one: the next way to fetch the page is tried.
        $this->assertNotInstanceOf(PrivateAddressException::class, $error = $this->fetch('/broken'));
        $this->assertInstanceOf(Throwable::class, $error);
    }

    public static function addresses(): array
    {
        $cases = [];
        foreach ([
            'https://example.com/a.jpg' => true,
            'http://EXAMPLE.com:8080/a (1).jpg?x=1#y' => true,
            'https://93.184.216.34/x' => true,
            'https://їжак.укр/a.jpg' => true,
            'https://api.telegram.org/file/x.jpg' => true,
            'http://localhost/' => false,
            'http://localhost./' => false,
            'http://a.localhost/' => false,
            'http://ⓛocalhost/' => false,
            'http://%6c%6fcalhost/' => false,
            'http://user@127.0.0.1/' => false,
            'http://127.0.0.1:3306/' => false,
            'http://10.1.2.3/' => false,
            'http://192.168.0.1/' => false,
            'http://169.254.169.254/latest' => false,
            'http://100.64.1.1/' => false,
            'http://0/' => false,
            'http://2130706433/' => false,
            'http://0x7f.1/' => false,
            'http://127.1/' => false,
            'http://[::1]/' => false,
            'http://intranet/' => false,
            'ftp://example.com/a.jpg' => false,
            'file:///etc/passwd' => false,
            '//example.com/a.jpg' => false,
            '/etc/passwd' => false,
            'http:///a.jpg' => false,
            '' => false,
        ] as $url => $isPublic) {
            $cases[$url] = [$url, $isPublic];
        }

        return $cases;
    }

    #[DataProvider('addresses')]
    public function test_only_outside_addresses_are_fetched(string $url, bool $isPublic): void
    {
        $this->assertSame($isPublic, FileHelper::isPublicUrl($url));
        if (!$isPublic) {
            Http::fake(['*' => Http::response('INSIDE')]);
            try {
                FileHelper::getUrl($url, true);
                $this->fail('Expected an exception');
            } catch (InvalidArgumentException) {
                // Not handed to the scrapers either.
                Http::assertNothingSent();
            }
        }
    }

    /** In its own process: PHP remembers which function a call in a namespace has found. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_name_is_checked_by_the_addresses_it_points_to(): void
    {
        eval('namespace App\Helpers; function gethostbynamel($host) { return ["inside.example" => ["93.184.216.34", "10.0.0.5"], "own.example" => ["127.0.0.1"], "out.example" => ["93.184.216.34"], "xn--fa-hia.example" => ["10.0.0.5"], "127.0.0.1" => ["127.0.0.1"]][$host] ?? false; }');

        $this->assertTrue(FileHelper::isPublicUrl('https://out.example/a.jpg'));
        $this->assertTrue(FileHelper::isPublicUrl('https://unknown.example/a.jpg'));
        $this->assertFalse(FileHelper::isPublicUrl('https://inside.example/a.jpg'));
        $this->assertFalse(FileHelper::isPublicUrl('https://faß.example/a.jpg'));

        // Our own address is fetched wherever it points on the server.
        $this->assertFalse(FileHelper::isPublicUrl('https://own.example/storage/a.jpg'));
        config(['app.url' => 'https://own.example']);
        $this->assertTrue(FileHelper::isPublicUrl('https://own.example/storage/a.jpg'));
        config(['app.url' => 'http://127.0.0.1']);
        $this->assertFalse(FileHelper::isPublicUrl('http://127.0.0.1/storage/a.jpg'));
    }
}
