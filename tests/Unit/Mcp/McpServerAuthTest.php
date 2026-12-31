<?php

namespace Tests\Unit\Mcp;

use Tests\TestCase;

class McpServerAuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mcp.token' => 'secret-mcp-token']);
    }

    protected function tearDown(): void
    {
        \App\Mcp\Secrets::forget();
        parent::tearDown();
    }

    private function rpc(string $method, array $params = [], ?string $token = 'secret-mcp-token'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], [
            'Accept' => 'application/json, text/event-stream',
        ] + ($token === null ? [] : ['Authorization' => "Bearer $token"]));
    }

    public function test_without_or_with_a_wrong_token_answers_401(): void
    {
        foreach ([null, 'wrong'] as $token) {
            $response = $this->rpc('initialize', [], $token);

            $response->assertStatus(401);
            $this->assertStringContainsString('Bearer', (string) $response->headers->get('WWW-Authenticate'));
        }
    }

    public function test_bad_tokens_are_throttled_before_they_are_logged(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        for ($i = 0; $i < 120; $i++) {
            $this->rpc('initialize', [], 'wrong');
        }

        $this->rpc('initialize', [], 'wrong')->assertStatus(429);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->times(120);
    }

    public function test_unset_server_token_refuses_everyone(): void
    {
        config(['services.mcp.token' => null]);

        $this->rpc('initialize')->assertStatus(401);
        $this->rpc('initialize', [], '')->assertStatus(401);
    }

    public function test_the_token_gets_the_server_and_its_tools(): void
    {
        $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']])
            ->assertOk()->assertJsonPath('result.serverInfo.name', 'Big Cats');

        $tools = collect($this->rpc('tools/list')->assertOk()->json('result.tools'))->keyBy('name');
        $this->assertEqualsCanonicalizing(
            ['photo_queue', 'photo_gone', 'photo_apply', 'photo_undo', 'photo_followup',
                'news_followup', 'news_clear_old', 'news_queue', 'news_item', 'news_apply', 'news_undo', 'news_clean', 'news_action', 'news_list', 'news_edit', 'photo_action', 'photo_list', 'bot_command', 'admin_stats', 'queue_jobs', 'logs', 'artisan', 'deploy', 'news_translation_queue',
                'news_translation_get', 'news_translation_save'],
            $tools->keys()->all()
        );
        $this->assertTrue($tools['photo_apply']['annotations']['destructiveHint']);
        $this->assertTrue($tools['photo_queue']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['news_apply']['annotations']['destructiveHint']);
        $this->assertTrue($tools['news_queue']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['deploy']['annotations']['destructiveHint']);
    }

    public function test_every_tool_schema_is_valid_and_survives_the_gateway(): void
    {
        $body = $this->rpc('tools/list')->assertOk()->getContent();
        // The gateway decodes the list into PHP arrays and encodes it again: {} comes back as []. Compared as
        // objects, any empty object anywhere in the list (also nested) shows up as a difference.
        $relayed = json_encode(json_decode($body, true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertEquals(json_decode($body), json_decode($relayed));

        foreach (json_decode($body)->result->tools as $tool) {
            $this->assertSame('object', $tool->inputSchema->type, $tool->name);
            $this->assertTrue(!isset($tool->inputSchema->properties) || is_object($tool->inputSchema->properties), "$tool->name properties must be an object");
        }

        $stats = collect(json_decode($relayed, true)['result']['tools'])->firstWhere('name', 'admin_stats');
        $this->assertSame(['type' => 'object'], $stats['inputSchema']);
        $this->assertTrue($stats['annotations']['readOnlyHint']);
    }

    /** An error a tool doesn't catch reaches the caller without keys, whatever APP_DEBUG is. */
    public function test_an_uncaught_error_reaches_the_caller_without_secrets(): void
    {
        config(['services.ifttt.webhook_key' => 'ifttt-secret-key-0123456789']);
        \App\Mcp\Secrets::forget();
        $this->app->bind(\App\Services\News\NewsFilterService::class, function () {
            throw new \RuntimeException('cURL error 28 for https://maker.ifttt.com/trigger/news/with/key/ifttt-secret-key-0123456789');
        });

        config(['app.debug' => true]);
        $body = $this->rpc('tools/call', ['name' => 'news_followup', 'arguments' => (object) []])->getContent();
        $this->assertStringContainsString('cURL error 28', $body);
        $this->assertStringContainsString('"jsonrpc"', $body);
        $this->assertStringNotContainsString('ifttt-secret-key', $body);

        config(['app.debug' => false]);
        $body = $this->rpc('tools/call', ['name' => 'news_followup', 'arguments' => (object) []])->getContent();
        $this->assertStringNotContainsString('cURL error 28', $body);
        $this->assertStringNotContainsString('ifttt-secret-key', $body);
    }
}
