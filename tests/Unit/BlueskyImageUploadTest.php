<?php

namespace Tests\Unit;

use App\Bluesky;
use App\Models\BlueskyConnection;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use ReflectionMethod;
use Tests\TestCase;

class BlueskyImageUploadTest extends TestCase
{
    private string $image;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();

        // a 1x1 PNG on disk, so no image download happens
        $this->image = tempnam(sys_get_temp_dir(), 'bsky') . '.png';
        file_put_contents($this->image, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
        ));
    }

    protected function tearDown(): void
    {
        @unlink($this->image);
        Sleep::fake(false); // the fake is static: don't leave it on for other tests
        parent::tearDown();
    }

    private function bluesky(): Bluesky
    {
        $connection = new BlueskyConnection();
        $connection->did = 'did:plc:test';
        $connection->jwt = 'jwt';
        $connection->refresh = null;

        return new Bluesky($connection);
    }

    private function upload(Bluesky $bluesky): ?object
    {
        $method = new ReflectionMethod(Bluesky::class, 'uploadImage');
        $method->setAccessible(true);

        return $method->invoke($bluesky, $this->image, true);
    }

    public function test_retries_a_refused_upload_and_returns_the_blob(): void
    {
        $busy = ['error' => 'NotEnoughResources', 'message' => 'NotEnoughResources'];
        Http::fake([
            '*' => Http::sequence()
                ->push($busy, 503)
                ->push($busy, 503)
                ->push(['blob' => ['ref' => 'abc']]),
        ]);

        $response = $this->upload($this->bluesky());

        $this->assertSame('abc', $response->blob->ref);
        Http::assertSentCount(3);
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(3)->seconds()]);
    }

    public function test_gives_up_after_four_attempts_with_a_plain_exception(): void
    {
        Http::fake([
            '*' => Http::response(['error' => 'NotEnoughResources', 'message' => 'NotEnoughResources'], 503),
        ]);

        try {
            $this->upload($this->bluesky());
            $this->fail('Expected an exception');
        } catch (Exception $e) {
            // before the fix this was a TypeError, which callers catching Exception did not catch
            $this->assertStringContainsString('NotEnoughResources', $e->getMessage());
        }

        Http::assertSentCount(4);
        Sleep::assertSequence([
            Sleep::for(1)->seconds(),
            Sleep::for(3)->seconds(),
            Sleep::for(6)->seconds(),
        ]);
    }

    public function test_post_still_goes_out_without_the_image_when_upload_keeps_failing(): void
    {
        Http::fake([
            '*/com.atproto.repo.uploadBlob' => Http::response(['error' => 'NotEnoughResources'], 503),
            // an error reply keeps post() from saving a Post row, so the test needs no DB
            '*/com.atproto.repo.createRecord' => Http::response(['error' => 'Stop', 'message' => 'test']),
            '*' => Http::response([]),
        ]);

        $this->bluesky()->post(
            ['text' => 'Тест', 'language' => 'uk'],
            [['path' => $this->image, 'text' => 'alt']]
        );

        Http::assertSentCount(5); // 4 upload attempts, then the post itself
        Http::assertSent(function ($request) {
            return str_ends_with($request->url(), 'com.atproto.repo.createRecord')
                && !isset($request['record']['embed']);
        });
    }

    public function test_vps_is_tried_only_on_the_first_read_attempt(): void
    {
        config([
            'scraper.url' => 'https://scraper.example/',
            'scraper.key' => 'scraper-key-1234567890',
            'scraper.vps_url' => 'https://vps.example/scrape',
            'scraper.vps_key' => 'vps-key-1234567890',
        ]);
        Http::fake([
            'scraper.example/*' => Http::response('out of credits', 403),
            'vps.example/*' => Http::response('<html>404</html>', 200),
            '*' => Http::response('forbidden', 403),
        ]);

        $method = new ReflectionMethod(Bluesky::class, 'uploadImage');
        $method->setAccessible(true);
        try {
            $method->invoke($this->bluesky(), 'https://cdn.example.com/lion.jpg');
            $this->fail('Expected an exception');
        } catch (Exception $e) {
            $this->assertSame('Unsupported image type!', $e->getMessage());
        }

        $vps = 0;
        $scraper = 0;
        Http::assertSent(function ($request) use (&$vps, &$scraper) {
            $vps += str_contains($request->url(), 'vps.example') ? 1 : 0;
            $scraper += str_contains($request->url(), 'scraper.example') ? 1 : 0;

            return true;
        });
        $this->assertSame(1, $vps);
        $this->assertSame(5, $scraper);
    }

    public function test_a_path_is_read_only_when_it_is_our_own_file(): void
    {
        Http::fake(['*' => Http::response(['blob' => ['ref' => 'abc']])]);
        $method = new ReflectionMethod(Bluesky::class, 'uploadImage');

        // An address that turns out to be a path, as a page's og:image can be.
        try {
            $method->invoke($this->bluesky(), $this->image);
            $this->fail('Expected an exception');
        } catch (Exception $e) {
            $this->assertSame('Unsupported image type!', $e->getMessage());
        }
        Http::assertNothingSent();
    }
}
