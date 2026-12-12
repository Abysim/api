<?php

namespace Tests\Unit\Mcp;

use App\Models\User;
use Laravel\Passport\Passport;
use Tests\TestCase;

class McpServerAuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        config(['passport.private_key' => $private, 'passport.public_key' => openssl_pkey_get_details($key)['key']]);
    }

    private function rpc(string $method, array $params = [], bool $bearer = true): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], [
            'Accept' => 'application/json, text/event-stream',
        ] + ($bearer ? ['Authorization' => 'Bearer test'] : []));
    }

    private function user(int $id): User
    {
        return (new User())->forceFill(['id' => $id, 'name' => "user $id"]);
    }

    public function test_without_a_token_answers_401_with_resource_metadata(): void
    {
        $response = $this->rpc('initialize', [], false);

        $response->assertStatus(401);
        $this->assertStringContainsString(
            'resource_metadata="' . url('/.well-known/oauth-protected-resource/mcp') . '"',
            $response->headers->get('WWW-Authenticate')
        );
    }

    public function test_401_does_not_depend_on_the_accept_header(): void
    {
        foreach (['text/event-stream', '*/*'] as $accept) {
            $response = $this->post('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], ['Accept' => $accept]);

            $response->assertStatus(401);
            $this->assertStringContainsString('resource_metadata=', (string) $response->headers->get('WWW-Authenticate'), $accept);
        }
    }

    public function test_other_users_and_tokens_without_the_scope_are_refused(): void
    {
        Passport::actingAs($this->user(2), ['mcp:use'], 'api');
        $this->rpc('initialize')->assertStatus(403);

        Passport::actingAs($this->user(User::OWNER_ID), [], 'api');
        $this->rpc('initialize')->assertStatus(403);

        // Passport's guard also takes a laravel_token cookie (forgeable with APP_KEY); without a bearer: refused.
        Passport::actingAs($this->user(User::OWNER_ID), ['mcp:use'], 'api');
        $this->rpc('initialize', [], false)->assertStatus(403);
    }

    public function test_owner_with_the_scope_gets_the_server_and_its_tools(): void
    {
        Passport::actingAs($this->user(User::OWNER_ID), ['mcp:use'], 'api');

        $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']])
            ->assertOk()->assertJsonPath('result.serverInfo.name', 'Big Cats');

        $tools = collect($this->rpc('tools/list')->assertOk()->json('result.tools'))->keyBy('name');
        $this->assertEqualsCanonicalizing(
            ['photo_queue', 'photo_gone', 'photo_apply', 'photo_undo', 'photo_followup',
                'news_followup', 'news_clear_old', 'news_queue', 'news_item', 'news_apply', 'news_undo', 'news_clean', 'news_action', 'news_list', 'news_edit', 'photo_action', 'photo_list', 'bot_command', 'admin_stats', 'bluesky_post', 'queue_jobs', 'logs', 'artisan', 'news_translation_queue',
                'news_translation_get', 'news_translation_save'],
            $tools->keys()->all()
        );
        $this->assertTrue($tools['photo_apply']['annotations']['destructiveHint']);
        $this->assertTrue($tools['photo_queue']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['news_apply']['annotations']['destructiveHint']);
        $this->assertTrue($tools['news_queue']['annotations']['readOnlyHint']);
    }
}
