<?php

namespace App\Http\Controllers;

use App\Enums\FlickrPhotoStatus;
use App\Services\Flickr\PhotoFilterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * HTTP endpoints for the photo-filter skill, so it runs without SSH (claude.ai, Claude Code). Bearer-auth via
 * PHOTO_FILTER_API_TOKEN (middleware api.token:photo_filter). Every check lives here and in PhotoFilterService.
 */
class PhotoFilterController extends Controller
{
    private const MAX_QUEUE = 200;
    private const MAX_GONE = 50;

    public function __construct(private readonly PhotoFilterService $service)
    {
    }

    /**
     * ?limit=&offset= JSON; &fresh=1 skips photos a run already kept; ?format=text returns the review sheet, with
     * &gone=id:code,id:code from the gone check.
     */
    public function queue(Request $request): JsonResponse|Response
    {
        $v = $request->validate([
            'limit' => 'integer|min:1|max:' . self::MAX_QUEUE,
            'offset' => 'integer|min:0',
            'format' => 'in:json,text',
            'fresh' => 'boolean',
            'gone' => ['string', 'max:20000', 'regex:/^\d+:\d+(,\d+:\d+)*$/'],
        ]);
        $dump = $this->service->queue((int) ($v['limit'] ?? 50), (int) ($v['offset'] ?? 0), (bool) ($v['fresh'] ?? false));
        if (($v['format'] ?? 'json') === 'json') {
            return response()->json($dump, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        $gone = [];
        foreach (array_filter(explode(',', $v['gone'] ?? '')) as $pair) {
            [$id, $code] = explode(':', $pair);
            $gone[(int) $id] = (int) $code;
        }

        return response($this->service->sheet($dump, $gone), 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * ?limit=&offset= (limit ≤ 50, about 0.4 s per photo); follow next_offset until it is null. &ids=1,2,3 checks
     * only those photos (still in review or approved).
     */
    public function gone(Request $request): JsonResponse
    {
        $v = $request->validate([
            'limit' => 'integer|min:1|max:' . self::MAX_GONE,
            'offset' => 'integer|min:0',
            'ids' => ['string', 'max:20000', 'regex:/^\d+(,\d+)*$/'],
        ]);
        set_time_limit(120);
        $ids = isset($v['ids']) ? array_map('intval', explode(',', $v['ids'])) : [];

        return response()->json(
            $this->service->gone((int) ($v['limit'] ?? self::MAX_GONE), (int) ($v['offset'] ?? 0), $ids),
            200, [], JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * Body: {"run": "...", "apply": false, "decisions": {"<id>": {"to": 4|7, "step": "...", "reason": "..."}},
     * "titles": {"<id>": {"title": "...", "tags": "#лев #білийлев", "reason": "..."}}, "kept": [ids]}.
     * Dry run unless "apply" is true.
     */
    public function apply(Request $request): JsonResponse
    {
        $v = $request->validate([
            'run' => ['required', 'string', 'max:64', 'regex:/^[\w.-]+$/'],
            'apply' => 'boolean',
            'decisions' => 'array|max:300',
            'decisions.*.to' => 'required|integer|in:' . FlickrPhotoStatus::REJECTED_MANUALLY->value . ',' . FlickrPhotoStatus::REMOVED_BY_AUTHOR->value,
            'decisions.*.step' => ['required', 'string', 'max:32', 'regex:/^[a-z-]+$/'],
            'decisions.*.reason' => 'required|string|max:200',
            'titles' => 'array|max:300',
            'titles.*' => 'array',
            'titles.*.title' => 'nullable|string|min:1|max:255',
            'titles.*.tags' => ['nullable', 'string', 'max:255', 'regex:/^#[\p{L}\p{N}_]+(?: #[\p{L}\p{N}_]+)*$/u'],
            'titles.*.reason' => 'nullable|string|max:200',
            'kept' => 'array|max:1000',
            'kept.*' => 'integer|min:1',
        ]);
        foreach (['decisions', 'titles'] as $key) {
            foreach (array_keys($v[$key] ?? []) as $id) {
                if (!preg_match('/^[1-9]\d*$/', (string) $id)) {
                    return response()->json(['message' => "$key: \"$id\" is not a photo id"], 422);
                }
            }
        }
        foreach ($v['titles'] ?? [] as $id => $change) {
            if (!isset($change['title']) && !isset($change['tags'])) {
                return response()->json(['message' => "titles.$id: give title or tags"], 422);
            }
        }

        $payload = array_intersect_key($v, array_flip(['decisions', 'titles', 'kept']));
        if (isset($payload['titles'])) {
            $payload['titles'] = array_map(fn ($c) => array_filter([
                'title' => isset($c['title']) ? trim($c['title']) : null,
                'tags' => $c['tags'] ?? null,
                'reason' => $c['reason'] ?? null,
            ], fn ($x) => $x !== null), $payload['titles']);
        }

        set_time_limit(300);

        return response()->json($this->service->apply($v['run'], $payload, (bool) ($v['apply'] ?? false)), 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** Body: {"run": "...", "ids": [ids], "apply": false}. Undoes what that run changed for those photos. */
    public function undo(Request $request): JsonResponse
    {
        $v = $request->validate([
            'run' => ['required', 'string', 'max:64', 'regex:/^[\w.-]+$/'],
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|min:1',
            'apply' => 'boolean',
        ]);
        set_time_limit(300);
        $result = $this->service->undo($v['run'], array_values(array_unique(array_map('intval', $v['ids']))), (bool) ($v['apply'] ?? false));

        return $result === null
            ? response()->json(['message' => "no run file {$v['run']}"], 404)
            : response()->json($result, 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** ?run= (default: the latest run with decisions or kept photos). */
    public function followup(Request $request): JsonResponse
    {
        $v = $request->validate(['run' => ['string', 'max:64', 'regex:/^[\w.-]+$/']]);
        $result = $this->service->followup($v['run'] ?? null);

        return $result === null
            ? response()->json(['message' => isset($v['run']) ? "no run file {$v['run']}" : 'no run file yet'], 404)
            : response()->json($result, 200, [], JSON_UNESCAPED_UNICODE);
    }
}
