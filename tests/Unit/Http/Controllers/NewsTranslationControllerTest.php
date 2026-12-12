<?php

namespace Tests\Unit\Http\Controllers;

use App\Services\News\NewsTranslationService;
use Mockery;
use Tests\TestCase;

class NewsTranslationControllerTest extends TestCase
{
    private $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.tqa.token' => 'tqa-token']);
        $this->service = Mockery::mock(NewsTranslationService::class);
        $this->app->instance(NewsTranslationService::class, $this->service);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer tqa-token', 'Accept' => 'application/json'];
    }

    public function test_show_maps_the_service_result(): void
    {
        $this->service->shouldReceive('show')->with(5)->andReturn(['id' => 5, 'lock' => 'x']);
        $this->service->shouldReceive('show')->with(6)->andReturn(null);

        $this->getJson('/news/5/translation', $this->headers())->assertOk()->assertExactJson(['id' => 5, 'lock' => 'x']);
        $this->getJson('/news/6/translation', $this->headers())->assertNotFound()->assertExactJson(['error' => 'not found']);
        $this->getJson('/news/5/translation', ['Accept' => 'application/json'])->assertUnauthorized();
    }

    public function test_title_longer_than_the_column_is_refused(): void
    {
        $this->app->instance(NewsTranslationService::class, new NewsTranslationService());

        $this->postJson('/news/5/translation', ['title' => str_repeat('я', 256), 'content' => 'C', 'lock' => str_repeat('a', 32)], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('title');
    }

    public function test_update_passes_the_body_and_keeps_the_service_status(): void
    {
        $body = ['title' => 'T', 'content' => 'C', 'lock' => str_repeat('a', 32)];
        $this->service->shouldReceive('update')->once()
            ->with(5, $body, Mockery::on(fn ($ctx) => array_keys($ctx) === ['ip', 'ua']))
            ->andReturn([409, ['error' => 'optimistic lock failed — publish_content changed since read']]);

        $this->postJson('/news/5/translation', $body, $this->headers())->assertStatus(409)
            ->assertExactJson(['error' => 'optimistic lock failed — publish_content changed since read']);
    }
}
