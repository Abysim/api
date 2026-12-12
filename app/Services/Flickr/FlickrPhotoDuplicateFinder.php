<?php

namespace App\Services\Flickr;

use App\Enums\FlickrPhotoStatus;
use Illuminate\Support\Facades\DB;

/**
 * Finds near-identical photos (by perceptual hash) for a page of admin rows.
 *
 * Uses the same Hamming threshold as FlickrPhotoController::checkDuplicate(),
 * so a photo that shows a match here is one the pipeline treats as a repeat.
 * One self-join query covers all visible rows, so the cost is one table scan
 * per visible row inside MySQL and a single round-trip per page render.
 */
class FlickrPhotoDuplicateFinder
{
    /**
     * Statuses worth comparing against: what is published or still in the queue.
     * Declined photos are left out: when two copies of one picture were both in
     * review and one was declined, the survivor would otherwise keep pointing at
     * its own declined twin.
     */
    public const MATCH_STATUSES = [
        FlickrPhotoStatus::PUBLISHED,
        FlickrPhotoStatus::APPROVED,
        FlickrPhotoStatus::PENDING_REVIEW,
    ];

    public const DEFAULT_LIMIT = 3;

    public function threshold(): int
    {
        return (int) config('services.flickr.hash_threshold', 10);
    }

    /**
     * @param int[] $ids photo ids shown on the current page
     *
     * @return array<int, array{matches: list<array{id: int, status: FlickrPhotoStatus, distance: int, url: ?string, image: ?string, title: ?string}>, total: int}>
     */
    public function findForIds(array $ids, ?int $threshold = null, int $limit = self::DEFAULT_LIMIT): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (empty($ids)) {
            return [];
        }

        $rows = DB::table('flickr_photos as c')
            ->join('flickr_photos as n', 'n.id', '!=', 'c.id')
            ->whereIn('c.id', $ids)
            ->whereNotNull('c.perceptual_hash')
            ->whereNotNull('n.perceptual_hash')
            ->whereIn('n.status', array_map(static fn (FlickrPhotoStatus $s): int => $s->value, self::MATCH_STATUSES))
            // A queued photo whose file is gone was deleted from review (Telegram "Delete" on a
            // duplicate keeps its status); published photos lose their file a day after posting.
            ->where(fn ($q) => $q->where('n.status', FlickrPhotoStatus::PUBLISHED->value)->orWhereNotNull('n.filename'))
            ->whereRaw('BIT_COUNT(c.perceptual_hash ^ n.perceptual_hash) <= ?', [$threshold ?? $this->threshold()])
            ->select([
                'c.id as photo_id',
                'n.id as match_id',
                'n.status as match_status',
                'n.url as match_url',
                'n.thumbnail_url as match_thumbnail_url',
                'n.source_url as match_source_url',
                'n.publish_title as match_title',
                DB::raw('BIT_COUNT(c.perceptual_hash ^ n.perceptual_hash) as distance'),
            ])
            ->get()
            ->map(static fn ($row): array => (array) $row)
            ->all();

        return self::groupMatches($rows, $limit);
    }

    /**
     * Groups raw join rows by photo, nearest first; published beats queued at equal distance.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array{matches: list<array{id: int, status: FlickrPhotoStatus, distance: int, url: ?string, image: ?string, title: ?string}>, total: int}>
     */
    public static function groupMatches(array $rows, int $limit = self::DEFAULT_LIMIT): array
    {
        $priority = array_flip(array_map(static fn (FlickrPhotoStatus $s): int => $s->value, self::MATCH_STATUSES));

        usort($rows, static fn (array $a, array $b): int =>
            [(int) $a['distance'], $priority[(int) $a['match_status']] ?? 99, (int) $a['match_id']]
            <=> [(int) $b['distance'], $priority[(int) $b['match_status']] ?? 99, (int) $b['match_id']]
        );

        $result = [];
        foreach ($rows as $row) {
            $photoId = (int) $row['photo_id'];
            $result[$photoId] ??= ['matches' => [], 'total' => 0];
            $result[$photoId]['total']++;

            if (count($result[$photoId]['matches']) >= $limit) {
                continue;
            }

            $result[$photoId]['matches'][] = [
                'id' => (int) $row['match_id'],
                'status' => FlickrPhotoStatus::from((int) $row['match_status']),
                'distance' => (int) $row['distance'],
                'url' => $row['match_url'] ?? null,
                'image' => ($row['match_thumbnail_url'] ?? null) ?: ($row['match_source_url'] ?? null),
                'title' => $row['match_title'] ?? null,
            ];
        }

        return $result;
    }

    public static function statusLabel(FlickrPhotoStatus $status): string
    {
        return match ($status) {
            FlickrPhotoStatus::PUBLISHED => 'опубліковане',
            FlickrPhotoStatus::APPROVED => 'схвалене, в черзі',
            FlickrPhotoStatus::PENDING_REVIEW => 'на розгляді',
            FlickrPhotoStatus::REJECTED_MANUALLY => 'відхилене вручну',
            default => mb_strtolower($status->name),
        };
    }
}
