<?php

namespace Tests\Feature\Filament;

use App\Enums\NewsStatus;
use App\Filament\Pages\NewsReview;
use App\Http\Controllers\NewsController;
use App\Models\News;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Longman\TelegramBot\Entities\Message;
use Mockery;
use Tests\TestCase;

/**
 * The news review page on an in-memory SQLite table. Items have no Telegram message (message_id null),
 * so saving them sends nothing to Telegram; NewsController is mocked where a button is pressed.
 */
class NewsReviewPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'telegram.admins' => '42',
        ]);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email');
            $t->string('password');
            $t->rememberToken();
            $t->timestamps();
        });
        Schema::create('news', function (Blueprint $t) {
            $t->id();
            $t->integer('status')->default(3);
            $t->timestamps();
            $t->date('date')->nullable();
            foreach (['platform', 'external_id', 'author', 'language', 'title', 'content', 'publish_title', 'publish_content', 'publish_tags',
                'media', 'filename', 'source', 'link', 'analysis', 'previous_analysis', 'content_hashes', 'published_url', 'original_title', 'original_content'] as $c) {
                $t->text($c)->nullable();
            }
            foreach (['is_content_cleaned', 'is_translated', 'is_auto', 'is_deep', 'is_deepest'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->integer('analysis_count')->default(0);
            $t->integer('message_id')->nullable();
            $t->timestamp('posted_at')->nullable();
            $t->timestamp('published_at')->nullable();
        });

        DB::table('news')->insert([
            [
                'id' => 1, 'status' => 3, 'date' => '2026-12-16', 'platform' => 'FreeNews', 'language' => 'en',
                'publish_title' => 'Lions return to Akagera', 'publish_content' => "First paragraph about lions.\n\n" . str_repeat('More text. ', 80) . 'TAIL-MARKER',
                'publish_tags' => '#лев', 'media' => 'https://cdn.example.com/lion.jpg', 'source' => 'Example Times',
                'link' => 'https://news.example.com/lions', 'analysis' => null,
            ],
            [
                'id' => 2, 'status' => 3, 'date' => '2026-12-16', 'platform' => 'FreeNews', 'language' => 'uk',
                'publish_title' => 'Тигри в Амурській області', 'publish_content' => 'Короткий текст.',
                'publish_tags' => '#тигр', 'media' => null, 'source' => 'Укрінформ',
                'link' => 'https://www.ukrinform.ua/tigers', 'analysis' => null,
            ],
            [
                'id' => 3, 'status' => 5, 'date' => '2026-12-15', 'platform' => 'FreeNews', 'language' => 'uk',
                'publish_title' => 'Схвалена новина', 'publish_content' => 'Текст.', 'publish_tags' => '#рись',
                'media' => null, 'source' => 'Джерело', 'link' => 'https://example.org/a', 'analysis' => null,
            ],
            [
                'id' => 4, 'status' => 4, 'date' => '2026-12-15', 'platform' => 'FreeNews', 'language' => 'uk',
                'publish_title' => 'Відхилена новина', 'publish_content' => 'Текст.', 'publish_tags' => null,
                'media' => null, 'source' => 'Джерело', 'link' => 'https://example.org/b', 'analysis' => null,
            ],
        ]);

        $this->actingAs(User::forceCreate(['id' => 1, 'name' => 'admin', 'email' => 'a@example.com', 'password' => 'x']));
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_cards_show_the_item_and_the_bots_buttons(): void
    {
        $html = Livewire::test(NewsReview::class)->html();

        $this->assertSame(2, substr_count($html, 'data-news-review-card='), 'items in review only');
        $this->assertStringContainsString('Lions return to Akagera', $html);
        $this->assertStringContainsString('First paragraph about lions.', $html);
        $this->assertStringContainsString('Показати весь текст', $html);
        $this->assertStringContainsString('TAIL-MARKER', $html, 'the full text is behind the toggle');
        $this->assertStringContainsString('src="https://cdn.example.com/lion.jpg"', $html);
        $this->assertStringContainsString('href="https://news.example.com/lions"', $html);
        $this->assertStringContainsString('Example Times', $html);
        $this->assertStringContainsString('news.example.com', $html);
        $this->assertStringNotContainsString('Відхилена новина', $html);
        $this->assertStringNotContainsString('Схвалена новина', $html);

        // #1 (English, not translated): the bot's keyboard has no Approve, but Clean, Reset, Translate.
        $buttons = fn (int $id) => collect(NewsReview::buttons(News::find($id)))->flatten(1)->pluck('action')->filter()->values()->all();
        $this->assertSame(['clean', 'reset', 'decline', 'offtopic', 'translate', 'auto'], $buttons(1));
        // #2 (Ukrainian): Approve instead of Reset, and nothing to translate.
        $this->assertSame(['clean', 'approve', 'decline', 'offtopic'], $buttons(2));

        $this->assertStringContainsString("press(1, 'translate')", $html);
        $this->assertStringContainsString("press(2, 'approve')", $html);
        $this->assertStringNotContainsString("press(1, 'approve')", $html);
        $this->assertStringContainsString('🛠️Title', $html);
        $this->assertStringContainsString('🔗Original', $html);
    }

    public function test_a_button_calls_the_bots_controller_method(): void
    {
        $controller = Mockery::mock(NewsController::class);
        $controller->shouldReceive('decline')->once()->withArgs(
            fn (News $news, Message $message) => $news->id === 2 && $message->getChat()->getId() == 42
        );
        $controller->shouldNotReceive('approve');
        $this->app->instance(NewsController::class, $controller);

        Livewire::test(NewsReview::class)
            ->call('press', 2, 'decline')
            ->assertNotified('#2: ❌Decline')
            // Not on #1's keyboard: nothing is called.
            ->call('press', 1, 'approve')
            ->assertNotified('#1: кнопки «approve» вже немає');
    }

    public function test_edit_buttons_set_the_field_like_the_bots_text_commands(): void
    {
        Livewire::test(NewsReview::class)
            ->callAction('edit', ['value' => 'Леви повертаються'], ['id' => 1, 'field' => 'title', 'label' => '🛠️Title'])
            ->assertHasNoActionErrors();

        $this->assertSame('Леви повертаються', News::find(1)->publish_title);
    }

    public function test_approved_tab_has_the_cancel_approval_button(): void
    {
        $html = Livewire::test(NewsReview::class)->call('setTab', 'approved')->html();

        $this->assertStringContainsString('Схвалена новина', $html);
        $this->assertStringNotContainsString('Lions return to Akagera', $html);
        $this->assertStringContainsString("press(3, 'cancel')", $html);
        $this->assertStringContainsString('Cancel Approval', $html);
    }

    public function test_analysis_opens_in_a_window(): void
    {
        DB::table('news')->where('id', 1)->update(['is_translated' => true, 'analysis' => "1. Виправити слово.\nТак"]);

        Livewire::test(NewsReview::class)
            ->call('press', 1, 'analysis')
            ->assertActionMounted('analysis')
            ->assertSee('Виправити слово.');
    }
}
