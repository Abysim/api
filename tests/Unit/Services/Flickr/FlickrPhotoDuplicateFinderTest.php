<?php

namespace Tests\Unit\Services\Flickr;

use App\Enums\FlickrPhotoStatus;
use App\Services\Flickr\FlickrPhotoDuplicateFinder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FlickrPhotoDuplicateFinderTest extends TestCase
{
    private function row(int $photo, int $match, FlickrPhotoStatus $status, int $distance, array $extra = []): array
    {
        return array_merge([
            'photo_id' => $photo,
            'match_id' => $match,
            'match_status' => $status->value,
            'match_url' => "https://www.flickr.com/photos/x/{$match}/",
            'match_thumbnail_url' => "https://live.staticflickr.com/t/{$match}_m.jpg",
            'match_source_url' => "https://live.staticflickr.com/s/{$match}_b.jpg",
            'match_title' => "Лев {$match}",
            'distance' => $distance,
        ], $extra);
    }

    public function test_group_matches_sorts_nearest_first_and_groups_by_photo(): void
    {
        $result = FlickrPhotoDuplicateFinder::groupMatches([
            $this->row(1, 10, FlickrPhotoStatus::PENDING_REVIEW, 8),
            $this->row(2, 20, FlickrPhotoStatus::APPROVED, 5),
            $this->row(1, 11, FlickrPhotoStatus::PUBLISHED, 3),
        ]);

        $this->assertSame([1, 2], array_keys($result));
        $this->assertSame([11, 10], array_column($result[1]['matches'], 'id'));
        $this->assertSame([3, 8], array_column($result[1]['matches'], 'distance'));
        $this->assertSame(FlickrPhotoStatus::PUBLISHED, $result[1]['matches'][0]['status']);
        $this->assertSame(2, $result[1]['total']);
        $this->assertSame(20, $result[2]['matches'][0]['id']);
    }

    public function test_group_matches_prefers_published_at_equal_distance(): void
    {
        $result = FlickrPhotoDuplicateFinder::groupMatches([
            $this->row(1, 10, FlickrPhotoStatus::PENDING_REVIEW, 4),
            $this->row(1, 12, FlickrPhotoStatus::PUBLISHED, 4),
            $this->row(1, 13, FlickrPhotoStatus::APPROVED, 4),
        ]);

        $this->assertSame([12, 13, 10], array_column($result[1]['matches'], 'id'));
    }

    public function test_group_matches_caps_shown_matches_but_counts_all(): void
    {
        $rows = [];
        for ($i = 0; $i < 5; $i++) {
            $rows[] = $this->row(1, 100 + $i, FlickrPhotoStatus::PENDING_REVIEW, $i);
        }

        $result = FlickrPhotoDuplicateFinder::groupMatches($rows, 3);

        $this->assertCount(3, $result[1]['matches']);
        $this->assertSame(5, $result[1]['total']);
        $this->assertSame([100, 101, 102], array_column($result[1]['matches'], 'id'));
    }

    public function test_group_matches_falls_back_to_source_url_for_image(): void
    {
        $result = FlickrPhotoDuplicateFinder::groupMatches([
            $this->row(1, 10, FlickrPhotoStatus::PUBLISHED, 2, ['match_thumbnail_url' => null]),
        ]);

        $this->assertSame('https://live.staticflickr.com/s/10_b.jpg', $result[1]['matches'][0]['image']);
    }

    public function test_group_matches_empty(): void
    {
        $this->assertSame([], FlickrPhotoDuplicateFinder::groupMatches([]));
    }

    public function test_status_labels_are_ukrainian_text(): void
    {
        $this->assertSame('опубліковане', FlickrPhotoDuplicateFinder::statusLabel(FlickrPhotoStatus::PUBLISHED));
        $this->assertSame('схвалене, в черзі', FlickrPhotoDuplicateFinder::statusLabel(FlickrPhotoStatus::APPROVED));
        $this->assertSame('на розгляді', FlickrPhotoDuplicateFinder::statusLabel(FlickrPhotoStatus::PENDING_REVIEW));
        $this->assertSame('відхилене вручну', FlickrPhotoDuplicateFinder::statusLabel(FlickrPhotoStatus::REJECTED_MANUALLY));
    }

    public function test_find_for_ids_without_ids_runs_no_query(): void
    {
        $queries = DB::connection()->pretend(function () {
            $this->assertSame([], (new FlickrPhotoDuplicateFinder())->findForIds([]));
        });

        $this->assertSame([], $queries);
    }

    public function test_find_for_ids_runs_one_bitwise_query_for_all_visible_rows(): void
    {
        config(['services.flickr.hash_threshold' => 10]);

        $queries = DB::connection()->pretend(function () {
            (new FlickrPhotoDuplicateFinder())->findForIds([5, 7, 5]);
        });

        $this->assertCount(1, $queries);
        $sql = $queries[0]['query'];
        // Bitwise ^, never logical XOR (MariaDB XOR is boolean).
        $this->assertStringContainsString('BIT_COUNT(c.perceptual_hash ^ n.perceptual_hash) <= 10', $sql);
        $this->assertStringNotContainsString(' XOR ', strtoupper($sql));
        $this->assertStringContainsString('`c`.`id` in (5, 7)', $sql);
        $this->assertStringContainsString('`n`.`status` in (6, 5, 3)', $sql);
        // Deleted queued copies (no file) don't count; published ones do even without a file.
        $this->assertStringContainsString('(`n`.`status` = 6 or `n`.`filename` is not null)', $sql);
        $this->assertStringNotContainsString('in (6, 5, 3, 4)', $sql);
    }
}
