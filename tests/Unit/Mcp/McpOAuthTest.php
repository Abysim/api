<?php

namespace Tests\Unit\Mcp;

use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Mockery;
use Tests\TestCase;

class McpOAuthTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_protected_resource_metadata_points_at_this_server(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertExactJson([
            'resource' => url('/mcp'),
            'authorization_servers' => [url('/mcp')],
            'scopes_supported' => ['mcp:use'],
        ]);
    }

    public function test_metadata_only_for_this_server(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource')->assertOk()->assertJsonPath('resource', url('/'));
        $this->getJson('/.well-known/oauth-protected-resource//evil.example/mcp')->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server/other')->assertNotFound();
    }

    public function test_authorization_server_metadata_lists_passport_endpoints(): void
    {
        $this->getJson('/.well-known/oauth-authorization-server/mcp')->assertOk()->assertJson([
            'issuer' => url('/mcp'),
            'authorization_endpoint' => url('/oauth/authorize'),
            'token_endpoint' => url('/oauth/token'),
            'registration_endpoint' => url('/oauth/register'),
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
        ]);
    }

    public function test_registers_a_public_client_for_an_allowed_redirect(): void
    {
        $client = (new Client())->forceFill(['id' => 7, 'name' => 'Claude']);
        $clients = Mockery::mock(ClientRepository::class);
        $clients->shouldReceive('create')->once()
            ->with(null, 'Claude', 'https://claude.ai/api/mcp/auth_callback,https://claude.com/api/mcp/auth_callback', null, false, false, false)
            ->andReturn($client);
        $this->app->instance(ClientRepository::class, $clients);

        $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'],
        ])->assertCreated()->assertJson([
            'client_id' => '7',
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
        ]);
    }

    public function test_refuses_redirects_other_than_the_claude_callbacks(): void
    {
        $clients = Mockery::mock(ClientRepository::class);
        $clients->shouldNotReceive('create');
        $this->app->instance(ClientRepository::class, $clients);
        $this->withoutMiddleware(ThrottleRequests::class);

        foreach ([
            [],
            ['redirect_uris' => 'https://claude.ai/cb'],
            ['redirect_uris' => ['http://claude.ai/cb']],
            ['redirect_uris' => ['https://claude.ai.evil.com/cb']],
            ['redirect_uris' => ['https://evil.com/claude.ai']],
            ['redirect_uris' => ['https://evil.com@claude.ai/cb']],
            ['redirect_uris' => ['https://claude.ai:8443/cb']],
            ['redirect_uris' => ['https://claude.ai/cb,https://evil.com/cb']],
            ['redirect_uris' => ['https://claude.ai/cb#x']],
            ['redirect_uris' => ['https://claude.ai/cb', 'https://evil.com/cb']],
            ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback/../../evil']],
            ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback?x=1']],
            ['redirect_uris' => ['https://CLAUDE.ai/api/mcp/auth_callback']],
            ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'https://claude.ai/oauth/other']],
        ] as $i => $body) {
            $this->postJson('/oauth/register', $body)->assertStatus(400, "case $i");
        }
    }
}
