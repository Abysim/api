<?php

namespace Tests\Unit\Mcp;

use App\Mcp\McpNotifier;
use App\Mcp\Secrets;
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

    /** @var int[] the seconds waited for Telegram's flood limit, in order */
    private array $waits = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'telegram.admins' => '42,43']);
        DB::purge('sqlite');
        foreach (['news', 'flickr_photos'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->integer('status')->default(3);
                $t->integer('message_id')->nullable();
            });
        }
    }

    protected function tearDown(): void
    {
        Secrets::forget();
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @param array<int, bool|int|string> $answers per send, in order: true ok, false refused, a number = 429 with that
     *                                             retry_after, 'down' = Telegram unreachable; then $ok
     */
    private function notifier(bool $ok = true, array $answers = []): McpNotifier
    {
        $notifier = Mockery::mock(McpNotifier::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $notifier->shouldReceive('sendMessage')->andReturnUsing(function (array $params) use ($ok, &$answers) {
            $this->sent[] = $params;
            $answer = $answers ? array_shift($answers) : $ok;
            if ($answer === 'down') {
                throw new RuntimeException('cURL error 28: Connection timed out');
            }

            return new ServerResponse(match (true) {
                $answer === true => ['ok' => true, 'result' => true],
                $answer === false => ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request'],
                default => ['ok' => false, 'error_code' => 429, 'description' => "Too Many Requests: retry after $answer", 'parameters' => ['retry_after' => $answer]],
            }, 'bot');
        });
        $notifier->shouldReceive('wait')->andReturnUsing(function (int $seconds) {
            $this->waits[] = $seconds;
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
        // #6 was declined: its post is deleted, but a rejected photo keeps its message_id.
        DB::table('flickr_photos')->insert([
            ['id' => 5, 'status' => 3, 'message_id' => 77],
            ['id' => 6, 'status' => 4, 'message_id' => 78],
            ['id' => 7, 'status' => 5, 'message_id' => 79],
        ]);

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
        $this->assertSame("MCP photo_apply, run r1:\n#6 -> status 4\n#9 skipped (status missing)\nrun file: 2 kept", $this->sent[2]['text']);
        // A second between the replies, none before the note that takes the rest.
        $this->assertSame([1], $this->waits);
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

    public function test_declined_photos_share_one_note_whatever_their_message_id(): void
    {
        DB::table('flickr_photos')->insert(array_map(fn ($id) => ['id' => $id, 'status' => $id === 3 ? 7 : 4, 'message_id' => 100 + $id], [1, 2, 3]));

        $this->notifier()->applied('photo_apply', 'r5', ['#1 -> status 4', '#2 -> status 4', '#3 -> status 7'], McpNotifier::PHOTO);

        $this->assertCount(1, $this->sent);
        $this->assertArrayNotHasKey('reply_to_message_id', $this->sent[0]);
        $this->assertSame("MCP photo_apply, run r5:\n#1 -> status 4\n#2 -> status 4\n#3 -> status 7", $this->sent[0]['text']);
    }

    public function test_when_telegram_says_slow_down_the_unsent_lines_go_in_one_note_after_the_wait(): void
    {
        DB::table('flickr_photos')->insert(array_map(fn ($id) => ['id' => $id, 'message_id' => 100 + $id], [1, 2, 3]));

        // Reply 1 goes out, reply 2 hits the flood limit, so does the first try of the note that takes the rest.
        $this->notifier(true, [true, 7, 5])->applied('photo_apply', 'r6', ['#1 set: Лев', '#2 set: Тигр', '#3 set: Рись', 'run file: 3 kept'], McpNotifier::PHOTO);

        $this->assertSame([101, 102, null, null], array_map(fn ($p) => $p['reply_to_message_id'] ?? null, $this->sent));
        $this->assertSame("MCP photo_apply, run r6:\n#2 set: Тигр\n#3 set: Рись\nrun file: 3 kept", $this->sent[3]['text']);
        $this->assertSame([1, 5], $this->waits);
    }

    public function test_a_big_run_replies_to_its_first_40_items_a_second_apart(): void
    {
        DB::table('flickr_photos')->insert(array_map(fn ($id) => ['id' => $id, 'message_id' => 100 + $id], range(1, 45)));

        $this->notifier()->applied('photo_apply', 'r7', array_map(fn ($id) => "#$id set: Лев", range(1, 45)), McpNotifier::PHOTO);

        $this->assertCount(41, $this->sent);
        $this->assertSame(range(101, 140), array_map(fn ($p) => $p['reply_to_message_id'], array_slice($this->sent, 0, 40)));
        $this->assertSame("MCP photo_apply, run r7:\n" . implode("\n", array_map(fn ($id) => "#$id set: Лев", range(41, 45))), $this->sent[40]['text']);
        $this->assertSame(array_fill(0, 39, 1), $this->waits);
    }

    public function test_when_telegram_is_unreachable_a_run_tries_twice_not_once_per_item(): void
    {
        DB::table('flickr_photos')->insert(array_map(fn ($id) => ['id' => $id, 'message_id' => 100 + $id], range(1, 30)));

        // The client has no timeout: each try can hang for the system's connect timeout.
        $this->notifier(true, array_fill(0, 31, 'down'))->applied('photo_apply', 'r8', array_map(fn ($id) => "#$id set: Лев", range(1, 30)), McpNotifier::PHOTO);

        $this->assertCount(2, $this->sent);
        $this->assertSame(101, $this->sent[0]['reply_to_message_id']);
        $this->assertArrayNotHasKey('reply_to_message_id', $this->sent[1]);
        $this->assertSame([], $this->waits);
    }

    public function test_a_single_note_waits_once_for_the_flood_limit_at_most_40_seconds(): void
    {
        $this->notifier(true, [90])->item('photo_action', 'photo #5 approve', 77);
        $this->assertSame([40], $this->waits);
        $this->assertCount(2, $this->sent);

        // Still refused after the wait: logged, not thrown, not tried a third time.
        $this->notifier(true, [3, 3])->applied('artisan', null, ['artisan news (run x)']);
        $this->assertSame([40, 3], $this->waits);
        $this->assertCount(4, $this->sent);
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

    public function test_a_failed_requests_address_is_sent_without_its_key(): void
    {
        config(['services.ifttt.webhook_key' => 'ifttt-secret-key-0123456789']);
        Secrets::forget();
        DB::table('news')->insert(['id' => 7, 'message_id' => 700]);
        $error = 'cURL error 28 for https://maker.ifttt.com/trigger/news/with/key/ifttt-secret-key-0123456789'
            . ' and https://api.telegram.org/file/bot123456:ABCdefGHIjklMNOpqrSTUvwxYZ0123456789/photos/file_1.jpg';

        $this->notifier()->applied('news_apply', 'r1', ["#7 error: $error"], McpNotifier::NEWS);
        $this->notifier()->item('news_action', $error, 700);

        $sent = implode("\n", array_column($this->sent, 'text'));
        $this->assertSame(2, substr_count($sent, 'cURL error 28'));
        $this->assertStringNotContainsString('ifttt-secret-key', $sent);
        $this->assertStringNotContainsString('ABCdef', $sent);
    }
}
