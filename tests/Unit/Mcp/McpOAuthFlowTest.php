<?php

namespace Tests\Unit\Mcp;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The whole connector flow with real Passport tokens, on sqlite in memory. */
class McpOAuthFlowTest extends TestCase
{
    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        foreach (['2014_10_12_000000_create_users_table', '2016_06_01_000001_create_oauth_auth_codes_table',
                     '2016_06_01_000002_create_oauth_access_tokens_table', '2016_06_01_000003_create_oauth_refresh_tokens_table',
                     '2016_06_01_000004_create_oauth_clients_table'] as $migration) {
            (include base_path("database/migrations/$migration.php"))->up();
        }
        foreach ([User::OWNER_ID, 2] as $id) {
            DB::table('users')->insert(['id' => $id, 'name' => "u$id", 'email' => "u$id@example.test", 'password' => Hash::make('x')]);
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        config(['passport.private_key' => $private, 'passport.public_key' => openssl_pkey_get_details($key)['key']]);
        $this->verifier = Str::random(64);
    }

    private function register(): string
    {
        return $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [self::CALLBACK]])
            ->assertCreated()->json('client_id');
    }

    private function authorizeQuery(string $clientId, string $method = 'S256'): string
    {
        $challenge = $method === 'S256' ? rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '=') : $this->verifier;

        return '/oauth/authorize?' . http_build_query([
            'client_id' => $clientId, 'redirect_uri' => self::CALLBACK, 'response_type' => 'code', 'scope' => 'mcp:use',
            'state' => 'st', 'code_challenge' => $challenge, 'code_challenge_method' => $method,
        ]);
    }

    /** Consent screen → approve → code → token. */
    private function token(int $userId, string $clientId): array
    {
        $this->actingAs(User::find($userId), 'web');
        $this->get($this->authorizeQuery($clientId))->assertOk()->assertSee('Authorize');
        $redirect = $this->post('/oauth/authorize', ['state' => 'st', 'client_id' => $clientId, 'auth_token' => session('authToken')])
            ->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::CALLBACK . '?code=', $redirect);
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame('st', $query['state']);

        return $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => self::CALLBACK,
            'code_verifier' => $this->verifier, 'code' => $query['code'],
        ])->assertOk()->json();
    }

    private function mcp(string $token): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
            'Authorization' => "Bearer $token", 'Accept' => 'application/json, text/event-stream',
        ]);
    }

    public function test_owner_connects_and_refreshes(): void
    {
        $clientId = $this->register();
        $token = $this->token(User::OWNER_ID, $clientId);

        $this->mcp($token['access_token'])->assertOk()->assertJsonCount(13, 'result.tools');

        $refreshed = $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $token['refresh_token']])
            ->assertOk()->json();
        $this->mcp($refreshed['access_token'])->assertOk();
        $this->mcp($token['access_token'])->assertUnauthorized();
    }

    public function test_another_users_token_is_revoked(): void
    {
        $token = $this->token(2, $this->register());

        $this->mcp($token['access_token'])->assertUnauthorized();
    }

    public function test_consent_is_asked_every_time_and_pkce_must_be_s256(): void
    {
        $clientId = $this->register();
        $this->token(User::OWNER_ID, $clientId);

        $this->get($this->authorizeQuery($clientId) . '&prompt=none')->assertOk()->assertSee('Authorize');
        $this->get($this->authorizeQuery($clientId, 'plain'))->assertStatus(400);
        $this->get(str_replace('code_challenge_method=S256', '', $this->authorizeQuery($clientId)))->assertStatus(400);
    }

    public function test_only_the_flow_routes_exist(): void
    {
        $this->actingAs(User::find(User::OWNER_ID), 'web');

        $this->getJson('/oauth/clients')->assertNotFound();
        $this->getJson('/oauth/tokens')->assertNotFound();
        $this->postJson('/oauth/personal-access-tokens')->assertNotFound();
    }
}
