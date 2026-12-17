<?php

namespace Tests\Unit\Helpers;

use App\Helpers\FileHelper;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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
        config(['scraper.url' => 'https://scraper.example/', 'scraper.key' => 'scraper-key-1234567890']);
        $token = '123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsawX';
        $urls = [
            "https://api.telegram.org/file/bot{$token}/photos/file_1.jpg",
            'https://cdn.example.com/img.jpg?token=abcdef123456',
            'https://cdn.example.com/img.jpg?w=1&key=abcdef123456',
        ];
        Http::fake([
            'scraper.example/*' => Http::response('SCRAPED', 200),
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
}
