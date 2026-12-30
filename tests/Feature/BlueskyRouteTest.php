<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
}
