<?php

namespace App\Http\Controllers;

use App\Services\Flickr\InvalidPhotoInput;
use App\Services\Flickr\PhotoFilterInput;
use App\Services\Flickr\PhotoFilterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * HTTP endpoints for the photo-filter skill, so it runs without SSH (claude.ai, Claude Code). Bearer-auth via
 * PHOTO_FILTER_API_TOKEN (middleware api.token:photo_filter). Input checks are in PhotoFilterInput, shared with the MCP tools.
 */
class PhotoFilterController extends Controller
{
    public function __construct(private readonly PhotoFilterService $service)
    {
    }

    /**
     * ?limit=&offset= JSON; &fresh=1 skips photos a run already kept; ?format=text returns the review sheet, with
     * &gone=id:code,id:code from the gone check.
     */
    public function queue(Request $request): JsonResponse|Response
    {
        $v = PhotoFilterInput::queue($request->all());
        $dump = $this->service->queue($v['limit'], $v['offset'], $v['fresh']);
        if ($v['format'] === 'json') {
            return response()->json($dump, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return response($this->service->sheet($dump, $v['gone']), 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * ?limit=&offset= (limit ≤ 50, about 0.4 s per photo); follow next_offset until it is null. &ids=1,2,3 checks
     * only those photos (still in review or approved).
     */
    public function gone(Request $request): JsonResponse
    {
        $v = PhotoFilterInput::gone($request->all());
        set_time_limit(120);

        return response()->json($this->service->gone($v['limit'], $v['offset'], $v['ids']), 200, [], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Body: {"run": "...", "apply": false, "decisions": {"<id>": {"to": 4|7, "step": "...", "reason": "..."}},
     * "titles": {"<id>": {"title": "...", "tags": "#лев #білийлев", "reason": "..."}}, "kept": [ids]}.
     * Dry run unless "apply" is true.
     */
    public function apply(Request $request): JsonResponse
    {
        try {
            $v = PhotoFilterInput::apply($request->all());
        } catch (InvalidPhotoInput $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        set_time_limit(300);

        return response()->json($this->service->apply($v['run'], $v['payload'], $v['apply']), 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** Body: {"run": "...", "ids": [ids], "apply": false}. Undoes what that run changed for those photos. */
    public function undo(Request $request): JsonResponse
    {
        $v = PhotoFilterInput::undo($request->all());
        set_time_limit(300);
        $result = $this->service->undo($v['run'], $v['ids'], $v['apply']);

        return $result === null
            ? response()->json(['message' => "no run file {$v['run']}"], 404)
            : response()->json($result, 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** ?run= (default: the latest run with decisions or kept photos). */
    public function followup(Request $request): JsonResponse
    {
        $run = PhotoFilterInput::followup($request->all());
        $result = $this->service->followup($run);

        return $result === null
            ? response()->json(['message' => $run !== null ? "no run file $run" : 'no run file yet'], 404)
            : response()->json($result, 200, [], JSON_UNESCAPED_UNICODE);
    }
}
