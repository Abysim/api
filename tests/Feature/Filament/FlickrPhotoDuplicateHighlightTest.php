<?php

namespace Tests\Feature\Filament;

use App\Enums\FlickrPhotoStatus;
use App\Filament\Resources\FlickrPhotoResource\Pages\ListFlickrPhotos;
use App\Models\FlickrPhoto;
use App\Models\User;
use App\Services\Flickr\FlickrPhotoDuplicateFinder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * Renders the Flickr review list on an in-memory SQLite table. The pHash query
 * itself is MySQL-only (BIT_COUNT, ^), so the finder is mocked here and its SQL
 * is covered in FlickrPhotoDuplicateFinderTest.
 */
class FlickrPhotoDuplicateHighlightTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email');
            $t->string('password');
            $t->rememberToken();
            $t->timestamps();
        });

        Schema::create('flickr_photos', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            foreach (['secret', 'owner', 'owner_username', 'owner_realname', 'title', 'description', 'tags', 'url',
                         'source_url', 'thumbnail_url', 'filename', 'classification', 'publish_title', 'publish_tags'] as $column) {
                $t->text($column)->nullable();
            }
            $t->integer('status')->default(0);
            $t->bigInteger('perceptual_hash')->nullable();
            $t->integer('thumbnail_width')->nullable();
            $t->integer('thumbnail_height')->nullable();
            $t->bigInteger('message_id')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('taken_at')->nullable();
            $t->timestamp('posted_at')->nullable();
            $t->timestamps();
        });

        $this->actingAs(User::forceCreate(['id' => 1, 'name' => 'admin', 'email' => 'a@example.com', 'password' => 'x']));
    }

    private function makePhoto(int $id, string $title, string $tags): void
    {
        $photo = new FlickrPhoto();
        $photo->id = $id;
        $photo->secret = 's';
        $photo->owner = 'o';
        $photo->owner_username = 'author';
        $photo->title = 'Lion';
        $photo->url = "https://www.flickr.com/photos/o/{$id}/";
        $photo->source_url = "https://live.staticflickr.com/{$id}.jpg";
        $photo->status = FlickrPhotoStatus::PENDING_REVIEW;
        $photo->publish_title = $title;
        $photo->publish_tags = $tags;
        $photo->perceptual_hash = $id;
        $photo->save();
    }

    public function test_list_shows_similar_photos_as_text_and_readable_title_and_tags(): void
    {
        $this->makePhoto(111, 'Лев у траві', '#лев');
        $this->makePhoto(333, 'Тигр біля води', '#тигр');

        $finder = Mockery::mock(FlickrPhotoDuplicateFinder::class)->makePartial();
        $finder->shouldReceive('findForIds')
            ->once() // one query for the whole page, not one per row
            ->withArgs(fn (array $ids) => collect([111, 333])->diff($ids)->isEmpty())
            ->andReturn(FlickrPhotoDuplicateFinder::groupMatches([[
                'photo_id' => 111,
                'match_id' => 222,
                'match_status' => FlickrPhotoStatus::PUBLISHED->value,
                'match_url' => 'https://www.flickr.com/photos/o/222/',
                'match_thumbnail_url' => 'https://live.staticflickr.com/222_m.jpg',
                'match_source_url' => null,
                'match_title' => 'Лев',
                'distance' => 4,
            ]]));
        $this->app->instance(FlickrPhotoDuplicateFinder::class, $finder);

        $html = Livewire::test(ListFlickrPhotos::class)->html();

        $this->assertSame(1, substr_count($html, 'data-flickr-duplicates='), 'only the photo with a match gets the line');
        $this->assertStringContainsString('Схожі фото (pHash ≤ 10):', $html);
        $this->assertStringContainsString('href="https://www.flickr.com/photos/o/222/"', $html);
        $this->assertStringContainsString('#222', $html);
        $this->assertStringContainsString('відстань 4, опубліковане', $html);
        $this->assertStringContainsString('alt="Фото #222"', $html);
        $this->assertStringContainsString('Назва (укр.): Лев у траві', $html);
        $this->assertStringContainsString('Теги: #тигр', $html);

        // Layout: Filament's cell wrapper is a flex row. The similar-photos line must sit in the
        // same block as the title input (stacked under it), not as a flex sibling beside it.
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $line = (new \DOMXPath($dom))->query('//*[@data-flickr-duplicates]')->item(0);
        $this->assertNotNull($line);
        $stack = $line->parentNode;
        $this->assertSame('w-full min-w-0', $stack->getAttribute('class'));
        $this->assertStringContainsString('fi-ta-text-input', $stack->firstElementChild->getAttribute('class'));
        $this->assertStringContainsString('flex', $stack->parentNode->getAttribute('class'), 'stack sits directly in the flex cell wrapper');
    }

    public function test_sorting_breaks_ties_by_id_and_is_kept_in_the_session(): void
    {
        // Same author and the same created_at, as photos from one fetch have.
        foreach ([333, 111, 222] as $id) {
            $this->makePhoto($id, 'Лев', '#лев');
        }
        FlickrPhoto::query()->update(['created_at' => '2026-12-13 10:00:00']);
        $finder = Mockery::mock(FlickrPhotoDuplicateFinder::class)->makePartial();
        $finder->shouldReceive('findForIds')->andReturn([]);
        $this->app->instance(FlickrPhotoDuplicateFinder::class, $finder);

        $list = Livewire::test(ListFlickrPhotos::class);
        $sql = fn () => $list->instance()->getFilteredSortedTableQuery()->toSql();

        $this->assertStringEndsWith('order by "created_at" desc, "flickr_photos"."id" asc', $sql());
        $list->sortTable('owner_username');
        $this->assertStringEndsWith('order by "owner_username" asc, "flickr_photos"."id" asc', $sql());
        $list->assertCanSeeTableRecords(FlickrPhoto::whereIn('id', [111, 222, 333])->orderBy('id')->get(), inOrder: true);

        // A new page load in the same session opens with the sort that was chosen.
        $this->assertStringEndsWith('order by "owner_username" asc, "flickr_photos"."id" asc', Livewire::test(ListFlickrPhotos::class)->instance()->getFilteredSortedTableQuery()->toSql());
    }
}
