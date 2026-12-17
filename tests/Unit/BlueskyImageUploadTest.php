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

        return $method->invoke($bluesky, $this->image);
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
}
