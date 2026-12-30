<?php

namespace Tests\Feature;

use App\Models\User;
use Atymic\Twitter\ApiV1\Contract\Twitter as TwitterV1;
use Atymic\Twitter\Facade\Twitter;
use Exception;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * /fediverse and /twitter connect the owner's accounts: they need the /admin login, work in the
 * browser that is signed in there, and never show text that came from another server.
 */
class AccountConnectionRoutesTest extends TestCase
{
    private const FAILED = 'Something went wrong while signing you up! The details are in the log.';

    /** Text of another server that must not reach the page. */
    private const OUTSIDE = '<b>outside</b>';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        $columns = [
            'users' => ['name', 'email', 'password', 'remember_token'],
            'fediverse_connections' => ['account_id', 'url', 'handle', 'client_id', 'client_secret', 'token', 'cat'],
            'twitter_connections' => ['handle', 'token', 'secret'],
        ];
        foreach ($columns as $table => $names) {
            Schema::create($table, function (Blueprint $t) use ($names) {
                $t->id();
                foreach ($names as $name) {
                    $t->string($name)->nullable();
                }
                $t->timestamps();
            });
        }

        Http::preventStrayRequests();
    }

    public static function routesOfBoth(): array
    {
        return [
            ['/fediverse/login?url=https://social.example'],
            ['/fediverse/callback?code=1'],
            ['/twitter/login'],
            ['/twitter/callback?oauth_verifier=1'],
        ];
    }

    #[DataProvider('routesOfBoth')]
    public function test_a_guest_goes_to_the_admin_login_and_nothing_is_requested(string $url): void
    {
        Http::fake();
        Twitter::shouldReceive('forApiV1')->never();

        // Values an earlier visit could have left in the session don't help.
        $this->withSession(['fedivese_client_id' => 'id', 'fediverse_url' => 'https://social.example/', 'oauth_request_token' => 't'])
            ->get($url)
            ->assertRedirect('/admin/login')
            // After the login Filament sends the browser on to this address.
            ->assertSessionHas('url.intended', fn (string $intended) => urldecode($intended) === url($url));

        Http::assertNothingSent();
    }

    #[DataProvider('routesOfBoth')]
    public function test_a_user_without_the_panel_is_refused(string $url): void
    {
        Http::fake();
        Twitter::shouldReceive('forApiV1')->never();

        $this->actingAs($this->user(2))->get($url)->assertForbidden();

        Http::assertNothingSent();
    }

    #[DataProvider('routesOfBoth')]
    public function test_a_login_from_before_a_password_change_is_over(string $url): void
    {
        Http::fake();
        Twitter::shouldReceive('forApiV1')->never();

        $this->actingAs($this->user(1))->withSession(['password_hash_web' => 'the-old-hash'])
            ->get($url)->assertRedirect('/admin/login');

        Http::assertNothingSent();
    }

    public function test_the_owner_connects_a_fediverse_account(): void
    {
        Http::fake([
            'https://social.example/api/v1/apps' => Http::response(['client_id' => 'id', 'client_secret' => 'app-secret']),
            'https://social.example/oauth/token' => Http::response(['access_token' => 'token']),
            'https://social.example/api/v1/accounts/verify_credentials' => Http::response(['id' => '77', 'username' => 'lion']),
        ]);
        $this->actingAs($this->user(1));

        $response = $this->get('/fediverse/login?url=https://social.example&cat=lion');
        $this->assertStringStartsWith('https://social.example/oauth/authorize?client_id=id&', $response->headers->get('Location'));
        $this->assertStringContainsString(urlencode(url('/fediverse/callback')), $response->headers->get('Location'));

        $this->get('/fediverse/callback?code=the-code')->assertOk()->assertSee('Congrats!');

        $this->assertDatabaseHas('fediverse_connections', [
            'account_id' => '77', 'url' => 'https://social.example/', 'cat' => 'lion', 'handle' => 'lion', 'token' => 'token',
        ]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'oauth/token') && $r['code'] === 'the-code');
    }

    public function test_the_owner_connects_a_twitter_account(): void
    {
        $twitter = Mockery::mock(TwitterV1::class);
        $twitter->shouldReceive('getRequestToken')->with(url('/twitter/callback'))
            ->andReturn(['oauth_token' => 'request', 'oauth_token_secret' => 'request-secret']);
        $twitter->shouldReceive('getAuthenticateUrl')->andReturn('https://api.twitter.com/oauth/authenticate?oauth_token=request');
        $twitter->shouldReceive('usingCredentials')->andReturnSelf();
        $twitter->shouldReceive('getAccessToken')->with('verifier')->andReturn(['oauth_token' => 'token', 'oauth_token_secret' => 'secret']);
        $twitter->shouldReceive('getCredentials')->andReturn((object) ['id' => 5, 'screen_name' => 'lion']);
        Twitter::shouldReceive('forApiV1')->andReturn($twitter);
        $this->actingAs($this->user(1));

        $this->get('/twitter/login')->assertRedirect('https://api.twitter.com/oauth/authenticate?oauth_token=request');
        $this->get('/twitter/callback?oauth_verifier=verifier')->assertOk()->assertSee('Congrats!');

        $this->assertDatabaseHas('twitter_connections', ['handle' => 'lion', 'token' => 'token']);
    }

    public static function fediverseFailures(): array
    {
        $broken = fn () => throw new ConnectionException(self::OUTSIDE);

        return [
            'no answer at login' => ['/fediverse/login?url=https://social.example/' . urlencode(self::OUTSIDE), ['*' => $broken]],
            'no answer for the token' => ['/fediverse/callback?code=1', ['*' => $broken]],
            'an error instead of the account' => ['/fediverse/callback?code=1', [
                '*/oauth/token' => fn () => Http::response(['access_token' => 'token']),
                '*' => fn () => Http::response(['error' => self::OUTSIDE]),
            ]],
            'a page instead of the account' => ['/fediverse/callback?code=1', [
                '*/oauth/token' => fn () => Http::response(['access_token' => 'token']),
                '*' => fn () => Http::response(self::OUTSIDE),
            ], null],
            'a list instead of the address' => ['/fediverse/login?url[]=x', [], null],
        ];
    }

    #[DataProvider('fediverseFailures')]
    public function test_a_fediverse_failure_shows_a_fixed_text_and_logs_the_reason(string $url, array $answers, ?string $logged = 'outside'): void
    {
        Http::fake($answers);
        Log::spy();

        $response = $this->actingAs($this->user(1))
            ->withSession(['fedivese_client_id' => 'id', 'fediverse_client_secret' => 's', 'fediverse_url' => 'https://social.example/'])
            ->get($url);

        $this->assertFixedText($response, $logged);
        $this->assertDatabaseCount('fediverse_connections', 0);
    }

    public function test_a_refused_token_is_logged_and_not_shown(): void
    {
        Http::fake(['*' => Http::response(['error' => self::OUTSIDE], 401)]);
        Log::spy();

        $this->actingAs($this->user(1))->withSession(['fedivese_client_id' => 'id', 'fediverse_url' => 'https://social.example/'])
            ->get('/fediverse/callback?code=1')
            ->assertOk()->assertContent('We could not log you in on Fediverse.');

        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message) => str_contains($message, 'HTTP 401') && str_contains($message, 'outside'));
    }

    public function test_an_address_that_is_not_one_shows_a_fixed_text(): void
    {
        Log::spy();

        $this->assertFixedText($this->actingAs($this->user(1))->get('/fediverse/login?url=' . urlencode('http:///' . self::OUTSIDE)));
    }

    public static function twitterFailures(): array
    {
        $refuse = fn () => throw new Exception(self::OUTSIDE);
        $token = fn () => ['oauth_token' => 't', 'oauth_token_secret' => 's'];

        return [
            'no answer at login' => ['/twitter/login', ['getRequestToken' => $refuse]],
            'no answer for the token' => ['/twitter/callback?oauth_verifier=1', ['getAccessToken' => $refuse]],
            'an error instead of the account' => ['/twitter/callback?oauth_verifier=1', [
                'getAccessToken' => $token, 'getCredentials' => fn () => (object) ['error' => self::OUTSIDE],
            ]],
        ];
    }

    #[DataProvider('twitterFailures')]
    public function test_a_twitter_failure_shows_a_fixed_text_and_logs_the_reason(string $url, array $answers): void
    {
        $twitter = Mockery::mock(TwitterV1::class);
        $twitter->shouldReceive('usingCredentials')->andReturnSelf();
        foreach ($answers as $method => $answer) {
            $twitter->shouldReceive($method)->andReturnUsing($answer);
        }
        Twitter::shouldReceive('forApiV1')->andReturn($twitter);
        Log::spy();

        $this->assertFixedText($this->actingAs($this->user(1))
            ->withSession(['oauth_request_token' => 't', 'oauth_request_token_secret' => 's'])->get($url));
        $this->assertDatabaseCount('twitter_connections', 0);
    }

    private function assertFixedText(TestResponse $response, ?string $logged = 'outside'): void
    {
        $this->assertSame(self::FAILED, $response->assertOk()->getContent());
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message) => $logged === null || str_contains($message, $logged));
    }

    private function user(int $id): User
    {
        return User::forceCreate(['id' => $id, 'name' => "User $id", 'email' => "u$id@example.com", 'password' => 'x']);
    }
}
