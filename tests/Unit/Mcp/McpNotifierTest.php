<?php

namespace Tests\Unit\Mcp;

use App\Mcp\McpNotifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Longman\TelegramBot\Entities\InlineKeyboard;
use Longman\TelegramBot\Entities\ServerResponse;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class McpNotifierTest extends TestCase
{
    /** @var array<int, array> the sendMessage params, in order */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'telegram.admins' => '42,43']);
        DB::purge('sqlite');
        foreach (['news', 'flickr_photos'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->integer('message_id')->nullable();
            });
        }
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function notifier(bool $ok = true): McpNotifier
    {
        $notifier = Mockery::mock(McpNotifier::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $notifier->shouldReceive('sendMessage')->andReturnUsing(function (array $params) use ($ok) {
            $this->sent[] = $params;

            return new ServerResponse($ok ? ['ok' => true, 'result' => true] : ['ok' => false, 'description' => 'Bad Request'], 'bot');
        });

        return $notifier;
    }

    private function assertDeleteButton(array $params): void
    {
        $this->assertInstanceOf(InlineKeyboard::class, $params['reply_markup']);
        $this->assertSame(
            ['inline_keyboard' => [[['text' => '❌Delete', 'callback_data' => 'delete']]]],
            json_decode(json_encode($params['reply_markup']), true)
        );
    }

    public function test_item_note_replies_to_the_review_post_with_a_delete_button(): void
    {
        $this->notifier()->item('photo_action', 'photo #5 approve', 77);

        $this->assertCount(1, $this->sent);
        $this->assertSame('42', $this->sent[0]['chat_id']);
        $this->assertSame("MCP photo_action:\nphoto #5 approve", $this->sent[0]['text']);
        $this->assertSame(77, $this->sent[0]['reply_to_message_id']);
        // A post deleted meanwhile (a decline) doesn't stop the note.
        $this->assertTrue($this->sent[0]['allow_sending_without_reply']);
        $this->assertDeleteButton($this->sent[0]);
    }

    public function test_a_note_without_a_post_is_plain_but_keeps_the_delete_button(): void
    {
        $this->notifier()->applied('artisan', null, ['artisan news (run x)']);

        $this->assertCount(1, $this->sent);
        $this->assertArrayNotHasKey('reply_to_message_id', $this->sent[0]);
        $this->assertSame("MCP artisan:\nartisan news (run x)", $this->sent[0]['text']);
        $this->assertDeleteButton($this->sent[0]);
    }

    public function test_run_lines_reply_per_item_and_the_rest_go_in_one_note(): void
    {
        DB::table('flickr_photos')->insert([['id' => 5, 'message_id' => 77], ['id' => 6, 'message_id' => null], ['id' => 7, 'message_id' => 79]]);

        $this->notifier()->applied('photo_apply', 'r1', [
            '#5 set: Лев',
            '#6 -> status 4',
            '#7 set: Тигр',
            '#5 tags fixed',
            '#9 skipped (status missing)',
            'run file: 2 kept',
        ], McpNotifier::PHOTO);

        $this->assertCount(3, $this->sent);
        $this->assertSame([77, "MCP photo_apply, run r1:\n#5 set: Лев\n#5 tags fixed"], [$this->sent[0]['reply_to_message_id'], $this->sent[0]['text']]);
        $this->assertSame([79, "MCP photo_apply, run r1:\n#7 set: Тигр"], [$this->sent[1]['reply_to_message_id'], $this->sent[1]['text']]);
        $this->assertArrayNotHasKey('reply_to_message_id', $this->sent[2]);
        $this->assertSame("MCP photo_apply, run r1:\nrun file: 2 kept\n#6 -> status 4\n#9 skipped (status missing)", $this->sent[2]['text']);
        array_map(fn ($p) => $this->assertDeleteButton($p), $this->sent);
    }

    public function test_run_with_every_item_quoted_sends_no_summary(): void
    {
        DB::table('news')->insert(['id' => 12, 'message_id' => 120]);

        $this->notifier()->applied('news_clean', 'r2', ['#12 cleaning queued | Лев'], McpNotifier::NEWS);

        $this->assertCount(1, $this->sent);
        $this->assertSame(120, $this->sent[0]['reply_to_message_id']);
    }

    public function test_news_ids_are_looked_up_in_news_not_photos(): void
    {
        DB::table('flickr_photos')->insert(['id' => 12, 'message_id' => 999]);

        $this->notifier()->applied('news_apply', 'r3', ['#12 -> status 4, review message deleted'], McpNotifier::NEWS);

        $this->assertCount(1, $this->sent);
        $this->assertArrayNotHasKey('reply_to_message_id', $this->sent[0]);
    }

    public function test_long_notes_are_cut_and_failures_never_throw(): void
    {
        $this->notifier(false)->applied('news_apply', 'r4', [str_repeat('я', 4000)]);
        $this->assertSame(3500 + mb_strlen("\n…"), mb_strlen($this->sent[0]['text']));

        $throwing = Mockery::mock(McpNotifier::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $throwing->shouldReceive('sendMessage')->andThrow(new RuntimeException('no bot'));
        $throwing->item('photo_action', 'photo #5 approve', 77);
        $this->addToAssertionCount(1);
    }
}
