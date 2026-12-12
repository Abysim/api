<?php

namespace App\Services\Flickr;

use App\Enums\FlickrPhotoStatus;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Input checks for the photo-filter operations, shared by the HTTP endpoints (PhotoFilterController) and the MCP
 * tools (App\Mcp\Tools\Photo*). Each method validates raw input and returns the arguments PhotoFilterService takes;
 * a bad input throws ValidationException.
 */
class PhotoFilterInput
{
    public const MAX_QUEUE = 200;
    public const MAX_GONE = 50;
    private const RUN = ['string', 'max:64', 'regex:/^[\w.-]+$/'];

    /** limit, offset, fresh, format (json|text) and gone ("id:code,id:code" from the gone check). */
    public static function queue(array $input): array
    {
        $v = Validator::validate($input, [
            'limit' => 'integer|min:1|max:' . self::MAX_QUEUE,
            'offset' => 'integer|min:0',
            'format' => 'in:json,text',
            'fresh' => 'boolean',
            'gone' => ['string', 'max:20000', 'regex:/^\d+:\d+(,\d+:\d+)*$/'],
        ]);
        $gone = [];
        foreach (array_filter(explode(',', $v['gone'] ?? '')) as $pair) {
            [$id, $code] = explode(':', $pair);
            $gone[(int) $id] = (int) $code;
        }

        return [
            'limit' => (int) ($v['limit'] ?? 50),
            'offset' => (int) ($v['offset'] ?? 0),
            'fresh' => (bool) ($v['fresh'] ?? false),
            'format' => $v['format'] ?? 'json',
            'gone' => $gone,
        ];
    }

    /** limit, offset, ids ("1,2,3" or a list of ids). */
    public static function gone(array $input): array
    {
        if (is_array($input['ids'] ?? null)) {
            $input['ids'] = implode(',', $input['ids']);
        }
        $v = Validator::validate($input, [
            'limit' => 'integer|min:1|max:' . self::MAX_GONE,
            'offset' => 'integer|min:0',
            'ids' => ['string', 'max:20000', 'regex:/^\d+(,\d+)*$/'],
        ]);
        $ids = isset($v['ids']) ? array_map('intval', explode(',', $v['ids'])) : [];
        if (count($ids) > self::MAX_GONE) {
            throw ValidationException::withMessages(['ids' => 'at most ' . self::MAX_GONE . ' ids per call']);
        }

        return ['limit' => (int) ($v['limit'] ?? self::MAX_GONE), 'offset' => (int) ($v['offset'] ?? 0), 'ids' => $ids];
    }

    /**
     * {"run": "...", "apply": false, "decisions": {"<id>": {"to": 4|7, "step": "...", "reason": "..."}},
     * "titles": {"<id>": {"title": "...", "tags": "#лев #білийлев", "reason": "..."}}, "kept": [ids]}.
     */
    public static function apply(array $input): array
    {
        $v = Validator::validate($input, [
            'run' => ['required', ...self::RUN],
            'apply' => 'boolean',
            'decisions' => 'array|max:50',
            'decisions.*.to' => 'required|integer|in:' . FlickrPhotoStatus::REJECTED_MANUALLY->value . ',' . FlickrPhotoStatus::REMOVED_BY_AUTHOR->value,
            'decisions.*.step' => ['required', 'string', 'max:32', 'regex:/^[a-z-]+$/'],
            'decisions.*.reason' => 'required|string|max:200',
            'titles' => 'array|max:100',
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
                    throw ValidationException::withMessages([$key => "\"$id\" is not a photo id"]);
                }
            }
        }
        foreach ($v['titles'] ?? [] as $id => $change) {
            if (!isset($change['title']) && !isset($change['tags'])) {
                throw ValidationException::withMessages(["titles.$id" => 'give title or tags']);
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

        return ['run' => $v['run'], 'payload' => $payload, 'apply' => (bool) ($v['apply'] ?? false)];
    }

    /** {"run": "...", "ids": [up to 10 ids], "apply": false}. */
    public static function undo(array $input): array
    {
        $v = Validator::validate($input, [
            'run' => ['required', ...self::RUN],
            'ids' => 'required|array|min:1|max:10',
            'ids.*' => 'integer|min:1',
            'apply' => 'boolean',
        ]);

        return [
            'run' => $v['run'],
            'ids' => array_values(array_unique(array_map('intval', $v['ids']))),
            'apply' => (bool) ($v['apply'] ?? false),
        ];
    }

    /** run (optional; default: the latest run with decisions or kept photos). */
    public static function followup(array $input): ?string
    {
        return Validator::validate($input, ['run' => self::RUN])['run'] ?? null;
    }
}
