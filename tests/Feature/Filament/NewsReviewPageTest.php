<?php

namespace Tests\Feature\Filament;

use App\Enums\NewsStatus;
use App\Filament\Pages\NewsReview;
use App\Filament\Resources\NewsResource\Pages\EditNews;
use App\Http\Controllers\Admin\NewsReviewImageController;
use App\Http\Controllers\NewsController;
use App\Models\News;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

        // The image route's file cache goes to a temporary storage folder.
        $this->storage = sys_get_temp_dir() . '/news-review-test-' . getmypid() . '-' . uniqid();
        mkdir($this->storage . '/app', 0777, true);
        $this->app->useStoragePath($this->storage);
    }

    private string $storage;

    protected function tearDown(): void
    {
        Mockery::close();
        if (isset($this->storage) && is_dir($this->storage)) {
            exec('rm -rf ' . escapeshellarg($this->storage));
        }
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
        )->andReturnUsing(function (News $news): void {
            $news->status = NewsStatus::REJECTED_MANUALLY;
            $news->save();
        });
        $controller->shouldNotReceive('approve');
        $this->app->instance(NewsController::class, $controller);

        Livewire::test(NewsReview::class)
            ->call('press', 2, 'decline')
            ->assertNotified('#2: ❌Decline: готово')
            // Not on #1's keyboard: nothing is called.
            ->call('press', 1, 'approve')
            ->assertNotified('#1: кнопки «approve» вже немає');
    }

    public function test_image_can_be_uploaded_from_the_device(): void
    {
        Http::fake();
        $args = ['id' => 1, 'field' => 'image', 'label' => '🛠️Image'];

        Livewire::test(NewsReview::class)
            ->callAction('edit', ['upload' => [UploadedFile::fake()->image('lion.jpg', 40, 30)]], $args)
            ->assertHasNoActionErrors()
            ->assertNotified('#1: збережено');

        $news = News::find(1);
        $prefix = rtrim(asset('storage/news'), '/') . '/';
        $this->assertStringStartsWith($prefix, $news->media);
        $name = substr($news->media, strlen($prefix));
        $this->assertMatchesRegularExpression('/^1[0-9a-f]{32}-u\d+\.jpg$/', $name);
        $this->assertFileExists($this->storage . '/app/public/news/' . $name);
        $this->assertSame($name, News::localMediaFilename($news->media));

        // The observer's reload takes the uploaded file as it is, without fetching our own address.
        $news->loadMediaFile();
        $this->assertSame($name, $news->fresh()->filename);
        Http::assertNothingSent();
        $this->assertStringContainsString('src="' . $news->getFileUrl() . '"', Livewire::test(NewsReview::class)->html());

        // Other addresses are not taken for an uploaded file.
        $this->assertNull(News::localMediaFilename('https://cdn.example.com/storage/news/' . $name));
        $this->assertNull(News::localMediaFilename($prefix . '../../.env'));
        $this->assertNull(News::localMediaFilename($prefix . 'missing.jpg'));
    }

    public function test_upload_that_is_not_an_image_is_refused(): void
    {
        $args = ['id' => 1, 'field' => 'image', 'label' => '🛠️Image'];

        Livewire::test(NewsReview::class)
            ->callAction('edit', ['upload' => [UploadedFile::fake()->createWithContent('lion.jpg', '<?php echo 1;')]], $args);

        $this->assertSame('https://cdn.example.com/lion.jpg', News::find(1)->media);
        $this->assertDirectoryDoesNotExist($this->storage . '/app/public/news');
    }

    public function test_title_edit_has_no_upload_field(): void
    {
        Livewire::test(NewsReview::class)
            ->mountAction('edit', ['id' => 1, 'field' => 'title', 'label' => '🛠️Title'])
            ->assertFormFieldExists('value', 'mountedActionForm')
            ->assertFormFieldDoesNotExist('upload', 'mountedActionForm');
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
    public function test_urls_from_news_sites_are_escaped_and_only_http(): void
    {
        DB::table('news')->where('id', 1)->update(['link' => 'https://evil.example/a"onmouseover="alert(1)', 'media' => 'javascript:alert(2)']);
        DB::table('news')->where('id', 2)->update(['link' => 'javascript:alert(3)']);

        $html = Livewire::test(NewsReview::class)->html();

        $this->assertStringNotContainsString('"onmouseover="', $html);
        $this->assertStringContainsString('href="https://evil.example/a&quot;onmouseover=&quot;alert(1)"', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('alert(2)', $html);
        // #2's 🔗Original is left out; its source shows as text.
        $this->assertSame(1, substr_count($html, 'data-action="url"'));
        $this->assertStringContainsString('Укрінформ', $html);
    }

    public function test_the_bot_token_never_reaches_the_page(): void
    {
        $telegram = 'https://api.telegram.org/file/bot123456:ABCdefGHIjklMNOpqrSTUvwxYZ0123456789/photos/file_1.jpg';
        DB::table('news')->where('id', 1)->update(['media' => $telegram]);

        $page = Livewire::test(NewsReview::class);
        $this->assertStringNotContainsString('ABCdef', $page->html());
        $this->assertStringContainsString('src="' . route('filament.admin.news-review.image', ['news' => 1]) . '"', $page->html());

        $page->mountAction('edit', ['id' => 1, 'field' => 'image', 'label' => '🛠️Image'])
            ->assertActionDataSet(['value' => 'https://api.telegram.org/file/bot<secret>/photos/file_1.jpg']);
        $page->callAction('edit', ['value' => 'https://api.telegram.org/file/bot<secret>/photos/file_1.jpg'], ['id' => 1, 'field' => 'image', 'label' => '🛠️Image'])
            ->assertNotified('#1: не збережено');
        $this->assertSame($telegram, News::find(1)->media);
    }

    public function test_image_route_serves_the_telegram_file_to_the_admin_only(): void
    {
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');
        Http::fake(['api.telegram.org/*' => Http::response($jpeg, 200), '*' => Http::response('<svg/>', 200)]);
        DB::table('news')->where('id', 1)->update(['media' => 'https://api.telegram.org/file/bot1:abc/photos/p.jpg']);
        $url = route('filament.admin.news-review.image', ['news' => 1]);

        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        // Not a Telegram file: not proxied.
        $this->get(route('filament.admin.news-review.image', ['news' => 2]))->assertNotFound();

        auth()->logout();
        $this->get($url)->assertRedirect();
    }

    public function test_a_failed_publish_is_reported_as_failed(): void
    {
        DB::table('news')->where('id', 2)->update(['platform' => 'article']);
        $controller = Mockery::mock(NewsController::class);
        // BigCats refused: the controller leaves the item as it was.
        $controller->shouldReceive('publishArticle')->once();
        $this->app->instance(NewsController::class, $controller);

        Livewire::test(NewsReview::class)
            ->call('press', 2, 'publishArticle')
            ->assertNotified('#2: 📤Publish не спрацювало');
    }

    public function test_query_methods_are_not_callable_from_the_browser(): void
    {
        foreach (['query', 'getItems'] as $method) {
            $this->assertFalse((new \ReflectionMethod(NewsReview::class, $method))->isPublic(), $method);
        }
    }

    public function test_image_route_errors_are_empty_and_the_file_is_cached(): void
    {
        config(['app.debug' => true]);
        $media = 'https://api.telegram.org/file/bot123456:ABCdefGHIjklMNOpqrSTUvwxYZ0123456789/photos/p.jpg';
        DB::table('news')->where('id', 1)->update(['media' => $media]);
        $url = route('filament.admin.news-review.image', ['news' => 1]);

        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');
        Http::fake(['*' => Http::sequence()->push('', 500)->push($jpeg, 200)->push($jpeg, 200)]);

        // Telegram down: an empty 502, not the debug page with the record (and the token).
        $response = $this->get($url)->assertStatus(502);
        $this->assertSame('', $response->getContent());

        // Served once from Telegram, then from the file cache.
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get($url)->assertOk();
        Http::assertSentCount(2);
        $this->assertFileExists(NewsReviewImageController::cachePath(1, $media));

        // A new image for the item replaces its cached file.
        $newMedia = str_replace('p.jpg', 'q.jpg', $media);
        DB::table('news')->where('id', 1)->update(['media' => $newMedia]);
        $this->get($url)->assertOk();
        $this->assertFileDoesNotExist(NewsReviewImageController::cachePath(1, $media));

        // A plain-http Telegram URL is not fetched, and the page shows no image for it.
        DB::table('news')->where('id', 1)->update(['media' => str_replace('https://', 'http://', $media)]);
        $this->assertSame('', $this->get($url)->assertNotFound()->getContent());
        $html = Livewire::test(NewsReview::class)->html();
        $this->assertStringNotContainsString('ABCdef', $html);
        $this->assertStringNotContainsString('news-review/image/1', $html);
    }

    public function test_button_labels_break_only_between_words(): void
    {
        $this->assertSame("❌Off\u{2011}topic", NewsReview::label('❌Off-topic'));
        $this->assertSame("🔄Reset\u{2060}🏴", NewsReview::label('🔄Reset🏴'));
        $this->assertSame('🛠️Image', NewsReview::label('🛠️Image'));

        $html = Livewire::test(NewsReview::class)->html();
        $this->assertStringContainsString("❌Off\u{2011}topic", $html);
        $this->assertStringContainsString('overflow-wrap: normal; word-break: normal;', $html);
        $this->assertStringNotContainsString('anywhere', NewsReview::BUTTON_STYLE);
        $this->assertStringContainsString('gap: ' . NewsReview::BUTTON_GAP, $html);
        // Rows wrap only where they can't fit (320 px); each button is never narrower than its longest word.
        $this->assertStringContainsString('.news-review-row { display: flex; flex-wrap: wrap;', $html);
        $this->assertStringNotContainsString('min-width: 0', NewsReview::BUTTON_STYLE);
        $this->assertStringContainsString('class="news-review-row"', $html);
        // Sort: 44 px, labelled, in the tabs' row and without Filament's negative margin (an inline style beats its class).
        preg_match('/<button[^>]*data-news-review-order[^>]*>/', $html, $tag);
        $this->assertStringContainsString('aria-label="Порядок: спершу старі"', $tag[0]);
        $this->assertStringContainsString('margin: 0;', $tag[0]);
        $this->assertStringContainsString('h-11 w-11', $tag[0]);
        $this->assertStringContainsString('flex-wrap: nowrap', $html);
    }

    public function test_news_form_masks_the_bot_token_in_media(): void
    {
        $media = 'https://api.telegram.org/file/bot123456:ABCdefGHIjklMNOpqrSTUvwxYZ0123456789/photos/p.jpg';
        $masked = 'https://api.telegram.org/file/bot<secret>/photos/p.jpg';
        DB::table('news')->where('id', 2)->update(['media' => $media]);

        $page = Livewire::test(EditNews::class, ['record' => 2]);
        $this->assertStringNotContainsString('ABCdef', $page->html());
        $page->assertFormSet(['media' => $masked]);

        // Saved with the masked value left as it is: the stored URL stays.
        $page->fillForm(['publish_title' => 'Новий заголовок'])->call('save')->assertHasNoFormErrors();
        $this->assertSame($media, News::find(2)->media);
        $this->assertSame('Новий заголовок', News::find(2)->publish_title);

        // Another masked value can't be saved.
        $page->fillForm(['media' => 'https://api.telegram.org/file/bot<secret>/photos/other.jpg'])->call('save')
            ->assertHasFormErrors(['media']);
        $this->assertSame($media, News::find(2)->media);

        // A new full URL is saved.
        $page->fillForm(['media' => 'https://cdn.example.com/new.jpg'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('https://cdn.example.com/new.jpg', News::find(2)->media);
    }

    public function test_a_media_url_with_a_key_goes_through_the_image_route(): void
    {
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');
        Http::fake(['*' => Http::response($jpeg, 200)]);
        $url = route('filament.admin.news-review.image', ['news' => 1]);

        // A public host: shown through the route, the key never in the page.
        DB::table('news')->where('id', 1)->update(['media' => 'https://93.184.215.14/photo.jpg?token=SECRETVALUE']);
        $html = Livewire::test(NewsReview::class)->html();
        $this->assertStringNotContainsString('SECRETVALUE', $html);
        $this->assertStringContainsString('src="' . $url . '"', $html);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame([], glob($this->storage . '/app/news-review-images/*.tmp'));

        // A private address is not fetched.
        DB::table('news')->where('id', 1)->update(['media' => 'https://127.0.0.1/photo.jpg?token=SECRETVALUE']);
        $this->get($url)->assertNotFound();
        DB::table('news')->where('id', 1)->update(['media' => 'https://10.0.0.5/photo.jpg?key=SECRETVALUE']);
        $this->get($url)->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_media_log_lines_mask_the_bot_token(): void
    {
        $media = 'https://api.telegram.org/file/bot123456:ABCdefGHIjklMNOpqrSTUvwxYZ0123456789/photos/p.jpg';
        DB::table('news')->where('id', 2)->update(['media' => $media]);
        config(['scraper.url' => 'https://scraper.example.com/']);
        Http::fake(['*' => Http::response('nope', 404)]);
        $lines = [];
        \Illuminate\Support\Facades\Log::listen(function ($event) use (&$lines) {
            $lines[] = $event->message;
        });

        News::find(2)->loadMediaFile();

        $this->assertNotEmpty($lines);
        $this->assertStringContainsString('News media file', implode("\n", $lines));
        $this->assertStringNotContainsString('ABCdef', implode("\n", $lines));
    }

    public function test_tabs_and_order_reload_the_list(): void
    {
        Livewire::test(NewsReview::class)
            ->call('setOrder', 'new')->assertSet('order', 'new')->assertSeeHtml('Порядок: спершу нові')
            ->call('setTab', 'review')->assertSet('tab', 'review')->assertSee('Lions return to Akagera');
    }
}
