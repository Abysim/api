<?php

namespace Tests\Unit\Helpers;

use App\Helpers\FileHelper;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateResponse;
use Tests\TestCase;

class FileHelperTest extends TestCase
{
    public function test_get_url_throws_for_file_scheme(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Only http/https URLs are supported');

        FileHelper::getUrl('file:///etc/passwd');
    }

    public function test_get_url_throws_for_ftp_scheme(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        FileHelper::getUrl('ftp://host/path');
    }

    public function test_get_url_throws_for_bare_path(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        FileHelper::getUrl('/var/www/secret');
    }

    public function test_get_url_throws_for_data_uri(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        FileHelper::getUrl('data:text/plain;base64,SGVsbG8=');
    }

    public function test_get_url_accepts_http_scheme(): void
    {
        Http::fake(['*' => Http::response('OK', 200)]);

        $result = FileHelper::getUrl('http://example.com/page');

        $this->assertSame('OK', $result);
    }

    public function test_get_url_accepts_https_scheme(): void
    {
        Http::fake(['*' => Http::response('OK', 200)]);

        $result = FileHelper::getUrl('https://example.com/page');

        $this->assertSame('OK', $result);
    }

    public function test_url_with_secret_is_not_sent_to_scraper(): void
    {
        $this->configureScrapers();
        $token = '123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsawX';
        $urls = [
            "https://api.telegram.org/file/bot{$token}/photos/file_1.jpg",
            'https://cdn.example.com/img.jpg?token=abcdef123456',
            'https://cdn.example.com/img.jpg?w=1&key=abcdef123456',
        ];
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
            'vps.example/*' => Http::response(self::png(), 200),
            '*' => Http::response('not found', 404),
        ]);

        foreach ($urls as $url) {
            try {
                FileHelper::getUrl($url, true);
                $this->fail('Expected an exception for ' . $url);
            } catch (\Exception $e) {
                $this->assertStringNotContainsString($token, $e->getMessage());
            }
        }

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'scraper.example'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'vps.example'));
    }

    public function test_plain_url_still_falls_back_to_scraper(): void
    {
        config(['scraper.url' => 'https://scraper.example/', 'scraper.key' => 'scraper-key-1234567890']);
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
            '*' => Http::response('blocked', 403),
        ]);

        $this->assertSame('SCRAPED', FileHelper::getUrl('https://news.example.com/article'));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'scraper.example'));
    }

    public function test_binary_direct_success_skips_both_scrapers(): void
    {
        $this->configureScrapers();
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
            'vps.example/*' => Http::response(self::png(), 200),
            '*' => Http::response('DIRECT', 200),
        ]);

        $this->assertSame('DIRECT', FileHelper::getUrl('https://cdn.example.com/lion.jpg', true));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'vps.example'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'scraper.example'));
    }

    public function test_binary_falls_back_to_vps_image(): void
    {
        $this->configureScrapers();
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
            'vps.example/*' => Http::response(self::png(), 200, ['Content-Type' => 'application/octet-stream']),
            '*' => Http::response('forbidden', 403),
        ]);

        $this->assertSame(self::png(), FileHelper::getUrl('https://live.staticflickr.com/1/2_b.jpg', true));
        Http::assertSent(function (Request $request) {
            return str_contains($request->url(), 'vps.example')
                && $request['api_key'] === 'vps-key-1234567890'
                && $request['url'] === 'https://live.staticflickr.com/1/2_b.jpg'
                && $request['raw'] === 'true';
        });
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'scraper.example'));
    }

    public function test_vps_html_page_goes_on_to_scraper(): void
    {
        $this->configureScrapers();
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
            'vps.example/*' => Http::response('<!DOCTYPE html><html><body>404 Not Found</body></html>', 200),
            '*' => Http::response('forbidden', 403),
        ]);

        $this->assertSame('SCRAPED', FileHelper::getUrl('https://cdn.example.com/lion.jpg', true));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'vps.example'));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'scraper.example'));
    }

    public function test_vps_busy_goes_on_to_scraper(): void
    {
        $this->configureScrapers();
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
            'vps.example/*' => Http::response('busy', 503, ['Retry-After' => '10']),
            '*' => Http::response('forbidden', 403),
        ]);

        $this->assertSame('SCRAPED', FileHelper::getUrl('https://cdn.example.com/lion.jpg', true));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'scraper.example'));
    }

    public function test_vps_empty_body_goes_on_to_scraper(): void
    {
        $this->configureScrapers();
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
            'vps.example/*' => Http::response('', 200),
            '*' => Http::response('forbidden', 403),
        ]);

        $this->assertSame('SCRAPED', FileHelper::getUrl('https://cdn.example.com/lion.jpg', true));
    }

    public function test_text_fetch_does_not_use_vps(): void
    {
        $this->configureScrapers();
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
            'vps.example/*' => Http::response(self::png(), 200),
            '*' => Http::response('forbidden', 403),
        ]);

        $this->assertSame('SCRAPED', FileHelper::getUrl('https://news.example.com/article'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'vps.example'));
    }

    public function test_vps_without_key_is_skipped(): void
    {
        $this->configureScrapers();
        config(['scraper.vps_key' => '']);
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
            'vps.example/*' => Http::response(self::png(), 200),
            '*' => Http::response('forbidden', 403),
        ]);

        $this->assertSame('SCRAPED', FileHelper::getUrl('https://cdn.example.com/lion.jpg', true));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'vps.example'));
    }

    public function test_vps_svg_goes_on_to_scraper(): void
    {
        $this->configureScrapers();
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><script>alert(1)</script></svg>';
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
            'vps.example/*' => Http::response($svg, 200),
            '*' => Http::response('forbidden', 403),
        ]);

        $this->assertSame('SCRAPED', FileHelper::getUrl('https://cdn.example.com/lion.jpg', true));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'vps.example'));
    }

    public function test_use_vps_false_skips_vps(): void
    {
        $this->configureScrapers();
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
            'vps.example/*' => Http::response(self::png(), 200),
            '*' => Http::response('forbidden', 403),
        ]);

        $this->assertSame('SCRAPED', FileHelper::getUrl('https://cdn.example.com/lion.jpg', true, false));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'vps.example'));
    }

    public function test_scraper_timeout_message_hides_the_key(): void
    {
        $this->configureScrapers();
        \App\Mcp\Secrets::forget();
        Http::fake([
            'scraper.example/*' => fn (Request $request) => throw new \Illuminate\Http\Client\ConnectionException(
                'cURL error 28: Operation timed out for ' . $request->url()
            ),
            'vps.example/*' => Http::response('busy', 503),
            '*' => Http::response('forbidden', 403),
        ]);

        try {
            FileHelper::getUrl('https://cdn.example.com/lion.jpg', true);
            $this->fail('Expected an exception');
        } catch (\Exception $e) {
            $this->assertStringContainsString('timed out', $e->getMessage());
            $this->assertStringNotContainsString('scraper-key-1234567890', $e->getMessage());
        }
        \App\Mcp\Secrets::forget();
    }

    public function test_scraper_error_body_hides_the_key(): void
    {
        $this->configureScrapers();
        \App\Mcp\Secrets::forget();
        Http::fake([
            'scraper.example/*' => Http::response('Invalid request for api_key=scraper-key-1234567890', 500),
            'vps.example/*' => Http::response('busy', 503),
            '*' => Http::response('forbidden', 403),
        ]);

        try {
            FileHelper::getUrl('https://cdn.example.com/lion.jpg', true);
            $this->fail('Expected an exception');
        } catch (\Exception $e) {
            $this->assertStringNotContainsString('scraper-key-1234567890', $e->getMessage());
        }
        \App\Mcp\Secrets::forget();
    }

    private function configureScrapers(): void
    {
        config([
            'scraper.url' => 'https://scraper.example/',
            'scraper.key' => 'scraper-key-1234567890',
            'scraper.vps_url' => 'https://vps.example/scrape',
            'scraper.vps_key' => 'vps-key-1234567890',
        ]);
    }

    /** A 1x1 PNG, so getMimeType() sees a real image. */
    private static function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
    }

    public function test_an_image_caption_is_plain_text_of_a_limited_length(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'caption');
        file_put_contents($path, self::png());
        $caption = fn (string $reply) => OpenAI::fake([CreateResponse::fake(['choices' => [['message' => ['content' => $reply]]]])])
            ? FileHelper::generateImageCaption($path, 'uk') : null;

        $long = trim(str_repeat('Рись іде снігом. ', 20));
        $this->assertSame($long, $caption($long));
        $this->assertSame('Рись на камені, напис «Sale» тут', $caption("Рись на  камені,\n<a href=\"https://evil.example\">напис</a> «Sale» https://evil.example/x www.evil.example тут"));
        $this->assertSame('Рись <3 кг і лев >200 кг, напис «» на паркані', $caption('Рись <3 кг і <b>лев</b> >200 кг, напис «www.zoo.ua» на паркані'));
        $this->assertSame(401, mb_strlen($caption(str_repeat('лев', 500))));
        unlink($path);
    }
}
