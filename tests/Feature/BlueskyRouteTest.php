<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * /bluesky posts only for a connection's own handle and secret, in every form a request may take.
 */
class BlueskyRouteTest extends TestCase
{
    private const POST = 'https://bsky.social/xrpc/com.atproto.repo.createRecord';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'comprehend.region' => null, // no language detection over the network
        ]);
        DB::purge('sqlite');
        // The text columns ignore letter case, as the live table's do.
        DB::statement('create table bluesky_connections (id integer primary key autoincrement, did text collate nocase,'
            . ' handle text collate nocase, secret text collate nocase, password text, jwt text, refresh text,'
            . ' created_at datetime, updated_at datetime)');
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            foreach (['connection', 'connection_id', 'post_id', 'parent_post_id', 'root_post_id'] as $column) {
                $t->string($column);
            }
            $t->timestamps();
        });
        DB::table('bluesky_connections')->insert([
            ['did' => 'did:plc:words', 'handle' => 'cats.example', 'secret' => 'right-secret', 'password' => 'p', 'jwt' => 'jwt'],
            ['did' => 'did:plc:digits', 'handle' => 'digits.example', 'secret' => '12345', 'password' => 'p', 'jwt' => 'jwt'],
            ['did' => 'did:plc:empty', 'handle' => 'empty.example', 'secret' => '', 'password' => 'p', 'jwt' => 'jwt'],
        ]);

        Http::preventStrayRequests();
        Http::fake([self::POST => Http::response(['uri' => 'at://post', 'cid' => 'cid'])]);
    }

    public static function requestForms(): array
    {
        return [
            'query' => [fn (TestCase $t, array $data) => $t->get('/bluesky?' . http_build_query($data))],
            'form' => [fn (TestCase $t, array $data) => $t->post('/bluesky', $data)],
            'json' => [fn (TestCase $t, array $data) => $t->postJson('/bluesky', $data)],
            'put json' => [fn (TestCase $t, array $data) => $t->putJson('/bluesky', $data)],
        ];
    }

    #[DataProvider('requestForms')]
    public function test_the_right_handle_and_secret_post(\Closure $send): void
    {
        $send($this, ['handle' => 'cats.example', 'secret' => 'right-secret', 'text' => 'Hello cats'])
            ->assertOk()->assertJson(['uri' => 'at://post']);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::POST
            && $request['repo'] === 'did:plc:words' && $request['record']['text'] === 'Hello cats');
    }

    public function test_a_secret_made_of_digits_may_come_as_a_number(): void
    {
        $this->postJson('/bluesky', ['handle' => 'digits.example', 'secret' => 12345, 'text' => 'Hello'])
            ->assertOk()->assertJson(['uri' => 'at://post']);

        Http::assertSent(fn (Request $request) => $request['repo'] === 'did:plc:digits');
    }

    public function test_the_handle_ignores_letter_case_and_the_secret_picks_the_connection(): void
    {
        DB::table('bluesky_connections')->insert(
            ['did' => 'did:plc:second', 'handle' => 'cats.example', 'secret' => 'second-secret', 'password' => 'p', 'jwt' => 'jwt'],
        );

        $this->postJson('/bluesky', ['handle' => 'Cats.Example', 'secret' => 'second-secret', 'text' => 'Hello'])
            ->assertOk()->assertJson(['uri' => 'at://post']);

        Http::assertSent(fn (Request $request) => $request['repo'] === 'did:plc:second');
    }

    public static function otherValues(): array
    {
        return [
            'wrong secret' => ['cats.example', 'wrong'],
            'wrong handle' => ['dogs.example', 'right-secret'],
            'secret of another connection' => ['cats.example', '12345'],
            'secret in other letter case' => ['cats.example', 'Right-Secret'],
            'another number' => ['digits.example', 123],
            'numbers' => [1, 2],
            'fraction' => ['cats.example', 0.5],
            'true' => [true, true],
            'false' => ['cats.example', false],
            'connection without a secret' => ['empty.example', '-'],
            'null' => ['cats.example', null],
            'list' => ['cats.example', ['right-secret']],
            'object' => ['cats.example', ['a' => 'right-secret']],
        ];
    }

    #[DataProvider('otherValues')]
    public function test_anything_else_gets_its_own_data_back(mixed $handle, mixed $secret): void
    {
        $bindings = [];
        DB::listen(function ($query) use (&$bindings) {
            array_push($bindings, ...$query->bindings);
        });
        $data = ['handle' => $handle, 'secret' => $secret, 'text' => 'Hello'];

        $this->postJson('/bluesky', $data)->assertOk()->assertExactJson($data);

        Http::assertNothingSent();
        foreach ($bindings as $binding) {
            $this->assertIsString($binding);
        }
    }

    /** What a request writes to the log, all lines and their context as one string. */
    private function logged(\Closure $send): string
    {
        $lines = '';
        Log::listen(function ($event) use (&$lines) {
            $lines .= $event->message . json_encode($event->context) . "\n";
        });
        $send();

        return $lines;
    }

    public function test_a_refused_request_writes_nothing_to_the_log(): void
    {
        $logged = $this->logged(function () {
            $this->postJson('/bluesky', ['handle' => 'cats.example', 'secret' => 'wrong', 'text' => 'Hello'])->assertOk();
            $this->get('/bluesky?handle=dogs.example&secret=right-secret')->assertOk();
            $this->postJson('/bluesky', [])->assertOk();
            $this->call('POST', '/bluesky', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"handle":"cats.example","number":1e999}')->assertOk();
        });

        $this->assertSame('', $logged);
    }

    public function test_a_posted_request_is_logged_without_its_secret_and_text(): void
    {
        $logged = $this->logged(fn () => $this->postJson(
            '/bluesky',
            ['handle' => 'cats.example', 'secret' => 'right-secret', 'text' => 'Hello cats', 'other' => 'more']
        )->assertOk());

        $this->assertStringContainsString('Bluesky request: {"handle":"cats.example","text_length":10,"image":false}', $logged);
        $this->assertStringNotContainsString('right-secret', $logged);
    }

    public function test_a_request_over_the_limit_is_refused_before_anything_else(): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $data = ['handle' => 'cats.example', 'secret' => 'right-secret', 'text' => str_repeat('a', 256 * 1024)];

        $logged = $this->logged(function () use ($data) {
            $this->postJson('/bluesky', $data)->assertStatus(413)->assertExactJson(['message' => 'The request is too large.']);
            // A multipart form's size is only in the header.
            $this->call('POST', '/bluesky', ['handle' => 'cats.example', 'secret' => 'right-secret'], [], [], ['HTTP_CONTENT_LENGTH' => 256 * 1024 + 1])
                ->assertStatus(413);
        });

        $this->assertSame('', $logged);
        $this->assertSame(0, $queries);
        Http::assertNothingSent();
    }

    public function test_a_long_post_within_the_limit_still_goes_out(): void
    {
        $this->postJson('/bluesky', ['handle' => 'cats.example', 'secret' => 'right-secret', 'text' => 'Hello', 'other' => str_repeat('a', 200 * 1024)])
            ->assertOk()->assertJson(['uri' => 'at://post']);
    }

    public static function badHandles(): array
    {
        return ['too long' => [str_repeat('a', 256)], 'not UTF-8' => ["cats\xff.example"]];
    }

    #[DataProvider('badHandles')]
    public function test_a_value_that_cannot_be_a_handle_never_reaches_the_database(string $handle): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $logged = $this->logged(fn () => $this->post('/bluesky', ['handle' => $handle, 'secret' => 'right-secret'])->assertOk());

        $this->assertSame(0, $queries);
        $this->assertSame('', $logged);
        Http::assertNothingSent();
    }
}
