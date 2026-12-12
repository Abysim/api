<?php

namespace Tests\Unit\Http\Controllers;

use App\Services\Flickr\PhotoFilterService;
use Mockery;
use Tests\TestCase;

class PhotoFilterControllerTest extends TestCase
{
    private const TOKEN = 'test-photo-filter-token';

    private $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.photo_filter.token' => self::TOKEN, 'services.tqa.token' => 'other-token']);
        $this->service = Mockery::mock(PhotoFilterService::class);
        $this->app->instance(PhotoFilterService::class, $this->service);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function headers(string $token = self::TOKEN): array
    {
        return ['Authorization' => "Bearer $token", 'Accept' => 'application/json'];
    }

    public function test_rejects_missing_or_other_token(): void
    {
        $this->service->shouldNotReceive('queue');

        $this->getJson('/flickr-photo/filter/queue')->assertStatus(401);
        $this->getJson('/flickr-photo/filter/queue', $this->headers('other-token'))->assertStatus(401);
    }

    public function test_rejects_when_server_token_unset(): void
    {
        config(['services.photo_filter.token' => null]);
        $this->service->shouldNotReceive('queue');

        $this->getJson('/flickr-photo/filter/queue', $this->headers())->assertStatus(401);
    }

    public function test_queue_json_passes_limit_and_offset(): void
    {
        $this->service->shouldReceive('queue')->once()->with(10, 20, true)->andReturn(['queue' => []]);

        $this->getJson('/flickr-photo/filter/queue?limit=10&offset=20&fresh=1', $this->headers())
            ->assertOk()->assertJson(['queue' => []]);
    }

    public function test_queue_text_parses_gone_ids(): void
    {
        $dump = ['queue' => []];
        $this->service->shouldReceive('queue')->once()->with(50, 0, false)->andReturn($dump);
        $this->service->shouldReceive('sheet')->once()->with($dump, [55455551889 => 1, 7 => 2])->andReturn("sheet\n");

        $response = $this->get('/flickr-photo/filter/queue?format=text&gone=55455551889:1,7:2', $this->headers());
        $response->assertOk();
        $this->assertSame("sheet\n", $response->getContent());
        $this->assertStringStartsWith('text/plain', $response->headers->get('Content-Type'));
    }

    public function test_queue_rejects_bad_parameters(): void
    {
        $this->service->shouldNotReceive('queue');

        $this->getJson('/flickr-photo/filter/queue?limit=500', $this->headers())->assertStatus(422);
        $this->getJson('/flickr-photo/filter/queue?format=text&gone=1;2', $this->headers())->assertStatus(422);
    }

    public function test_gone_caps_limit(): void
    {
        $this->service->shouldReceive('gone')->once()->with(50, 0, [])->andReturn(['gone' => []]);
        $this->service->shouldReceive('gone')->once()->with(50, 0, [55455551889, 7])->andReturn(['gone' => []]);

        $this->getJson('/flickr-photo/filter/gone', $this->headers())->assertOk();
        $this->getJson('/flickr-photo/filter/gone?ids=55455551889,7', $this->headers())->assertOk();
        $this->getJson('/flickr-photo/filter/gone?limit=51', $this->headers())->assertStatus(422);
        $this->getJson('/flickr-photo/filter/gone?ids=1;2', $this->headers())->assertStatus(422);
    }

    public function test_apply_is_a_dry_run_by_default(): void
    {
        $this->service->shouldReceive('apply')->once()
            ->with('2026-12-12-1200', [
                'decisions' => [55455551889 => ['to' => 7, 'step' => 'gone', 'reason' => 'deleted on Flickr']],
                'titles' => [55348151494 => ['title' => 'Рись позіхає', 'tags' => '#рись', 'reason' => 'bobcat']],
                'kept' => [1, 2],
            ], false)
            ->andReturn(['applied' => false, 'lines' => []]);

        $this->postJson('/flickr-photo/filter/apply', [
            'run' => '2026-12-12-1200',
            'decisions' => ['55455551889' => ['to' => 7, 'step' => 'gone', 'reason' => 'deleted on Flickr']],
            'titles' => ['55348151494' => ['title' => ' Рись позіхає ', 'tags' => '#рись', 'reason' => 'bobcat']],
            'kept' => [1, 2],
        ], $this->headers())->assertOk()->assertJson(['applied' => false]);
    }

    public function test_apply_passes_apply_flag(): void
    {
        $this->service->shouldReceive('apply')->once()->with('r1', ['kept' => [5]], true)->andReturn(['applied' => true]);

        $this->postJson('/flickr-photo/filter/apply', ['run' => 'r1', 'apply' => true, 'kept' => [5]], $this->headers())
            ->assertOk();
    }

    public function test_apply_rejects_bad_payloads(): void
    {
        $this->service->shouldNotReceive('apply');
        $decision = fn (array $d) => ['run' => 'r1', 'decisions' => ['55455551889' => $d + ['to' => 4, 'step' => 'repeat', 'reason' => 'x']]];

        foreach ([
            ['decisions' => []],
            ['run' => '../etc', 'kept' => [1]],
            $decision(['to' => 5]),
            $decision(['to' => 6]),
            $decision(['step' => 'Bad Step']),
            ['run' => 'r1', 'decisions' => ['abc' => ['to' => 4, 'step' => 'repeat', 'reason' => 'x']]],
            ['run' => 'r1', 'titles' => ['1' => ['tags' => 'рись']]],
            ['run' => 'r1', 'titles' => ['1' => ['tags' => '#рись  #лев']]],
            ['run' => 'r1', 'titles' => ['1' => ['reason' => 'nothing to change']]],
            ['run' => 'r1', 'kept' => ['x']],
        ] as $i => $body) {
            $this->postJson('/flickr-photo/filter/apply', $body, $this->headers())->assertStatus(422, "case $i");
        }
    }

    public function test_undo_is_a_dry_run_by_default_and_validates(): void
    {
        $this->service->shouldReceive('undo')->once()->with('r1', [55455551889, 7], false)->andReturn(['applied' => false, 'lines' => []]);
        $this->service->shouldReceive('undo')->once()->with('r2', [7], true)->andReturn(null);

        $this->postJson('/flickr-photo/filter/undo', ['run' => 'r1', 'ids' => [55455551889, 7, 7]], $this->headers())->assertOk();
        $this->postJson('/flickr-photo/filter/undo', ['run' => 'r2', 'ids' => [7], 'apply' => true], $this->headers())->assertStatus(404);
        $this->postJson('/flickr-photo/filter/undo', ['run' => 'r1', 'ids' => []], $this->headers())->assertStatus(422);
        $this->postJson('/flickr-photo/filter/undo', ['run' => '../x', 'ids' => [1]], $this->headers())->assertStatus(422);
    }

    public function test_keeps_the_old_responses_of_the_shared_input_checks(): void
    {
        $this->service->shouldNotReceive('apply');
        $this->service->shouldReceive('gone')->once()->with(50, 0, range(1, 60))->andReturn(['gone' => [], 'next_offset' => 50]);
        $this->service->shouldReceive('followup')->once()->with('r1')->andReturn(['run' => 'r1']);

        $this->postJson('/flickr-photo/filter/apply', ['run' => 'r1', 'decisions' => ['x' => ['to' => 4, 'step' => 'gone', 'reason' => 'r']]], $this->headers())
            ->assertStatus(422)->assertExactJson(['message' => 'decisions: "x" is not a photo id']);
        $this->postJson('/flickr-photo/filter/apply', ['run' => 'r1', 'titles' => ['5' => ['reason' => 'r']]], $this->headers())
            ->assertStatus(422)->assertExactJson(['message' => 'titles.5: give title or tags']);
        $this->getJson('/flickr-photo/filter/gone?ids=' . implode(',', range(1, 60)), $this->headers())->assertOk();
        $this->getJson('/flickr-photo/filter/gone?ids[]=1', $this->headers())->assertStatus(422);
        $this->json('GET', '/flickr-photo/filter/followup', ['run' => 'r1'], $this->headers())->assertOk();
    }

    public function test_followup_404_without_run_file(): void
    {
        $this->service->shouldReceive('followup')->once()->with(null)->andReturn(null);

        $this->getJson('/flickr-photo/filter/followup', $this->headers())->assertStatus(404);
    }
}
