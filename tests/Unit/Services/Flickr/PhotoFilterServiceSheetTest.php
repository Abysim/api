<?php

namespace Tests\Unit\Services\Flickr;

use App\Http\Controllers\FlickrPhotoController;
use App\Services\Flickr\FlickrPhotoDuplicateFinder;
use App\Services\Flickr\PhotoFilterService;
use Mockery;
use PHPUnit\Framework\TestCase;

class PhotoFilterServiceSheetTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
    }

    private function photo(array $overrides): array
    {
        return $overrides + [
            'owner' => '8070463@N03', 'owner_name' => 'Tambako The Jaguar', 'created_at' => '2026-12-02 12:00:00',
            'title' => 'Bobcat yawning', 'publish_title' => 'Бобкат позіхає', 'tags' => ['bobcat', 'zoo'],
            'publish_tags' => '#рись', 'description' => '', 'classification' => ['LYNX 100'],
            'page' => 'https://www.flickr.com/photos/x/1/', 'file_url' => 'https://api.abysim.com/storage/flickr/1.jpg',
            'file_size' => 2048, 'matches' => [], 'match_total' => 0,
        ];
    }

    public function test_sheet_groups_by_owner_and_marks_gone_and_hints(): void
    {
        $service = new PhotoFilterService(Mockery::mock(FlickrPhotoDuplicateFinder::class), Mockery::mock(FlickrPhotoController::class));
        $dump = [
            'total_in_review' => 3, 'approved' => 2, 'offset' => 0, 'threshold' => 10,
            'owners' => ['8070463@N03' => [6 => 305, 4 => 14, 1 => 1, 8 => 2]],
            'queue' => [
                $this->photo(['id' => 1, 'owner' => 'solo', 'owner_name' => '', 'title' => 'DSCF2003', 'file_size' => null]),
                $this->photo(['id' => 2, 'matches' => [
                    ['id' => 1, 'distance' => 0, 'status' => 3, 'same_owner' => false, 'image' => 'https://live.staticflickr.com/65535/1_abc_z.jpg'],
                    ['id' => 4, 'distance' => 8, 'status' => 6, 'same_owner' => true, 'image' => null],
                ], 'match_total' => 3]),
                $this->photo(['id' => 3, 'title' => 'Bronze lion statue', 'description' => str_repeat('a', 200)]),
            ],
        ];

        $sheet = $service->sheet($dump, [1 => 1], strtotime('2026-12-12 12:00:00 UTC'));

        $this->assertStringContainsString('approved by the user: 2', $sheet);
        $this->assertStringContainsString('GONE FROM FLICKR (1; code 1 deleted, 2 private): #1 (code 1)', $sheet);
        $this->assertLessThan(strpos($sheet, '== solo'), strpos($sheet, '== Tambako The Jaguar (8070463@N03): 2 in review here; all-time published 305, declined 14, auto-rejected 3'));
        $this->assertStringContainsString('#1 | 10d in queue | file none | GONE FROM FLICKR | hints: filename-title', $sheet);
        $this->assertStringContainsString('  similar: #1 d=0 in review (other owner) GONE; #4 d=8 published; +1 more', $sheet);
        $this->assertStringContainsString("\n    #1 image: https://live.staticflickr.com/65535/1_abc_z.jpg\n", $sheet);
        $this->assertStringNotContainsString('#4 image:', $sheet);
        $this->assertStringContainsString('#3 | 10d in queue | file 2K | hints: not-animal', $sheet);
        $this->assertStringContainsString('  desc: ' . str_repeat('a', 159) . '…', $sheet);
    }

    public function test_sheet_without_gone_says_so(): void
    {
        $service = new PhotoFilterService(Mockery::mock(FlickrPhotoDuplicateFinder::class), Mockery::mock(FlickrPhotoController::class));
        $sheet = $service->sheet(['total_in_review' => 0, 'approved' => 0, 'offset' => 0, 'threshold' => 10, 'owners' => [], 'queue' => []], []);

        $this->assertStringContainsString('GONE FROM FLICKR: none given', $sheet);
    }
}
