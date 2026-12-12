<?php

namespace Tests\Unit\Mcp;

use App\Listeners\RevokeNonOwnerToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Events\AccessTokenCreated;
use Tests\TestCase;

class RevokeNonOwnerTokenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        (include base_path('database/migrations/2016_06_01_000002_create_oauth_access_tokens_table.php'))->up();
        DB::table('oauth_access_tokens')->insert([
            ['id' => 'owner', 'user_id' => User::OWNER_ID, 'client_id' => 1, 'revoked' => false],
            ['id' => 'other', 'user_id' => 2, 'client_id' => 1, 'revoked' => false],
        ]);
    }

    public function test_revokes_only_tokens_of_other_users(): void
    {
        $listener = new RevokeNonOwnerToken();
        $listener->handle(new AccessTokenCreated('owner', User::OWNER_ID, 1));
        $listener->handle(new AccessTokenCreated('other', 2, 1));

        $this->assertSame(['other' => 1, 'owner' => 0], DB::table('oauth_access_tokens')->orderBy('id')->pluck('revoked', 'id')->map(fn ($r) => (int) $r)->all());
    }
}
