<?php

namespace App\Services\News;

use App\Models\News;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Read and write an article's translation for the translation-QA workflow, shared by NewsTranslationController
 * (bearer-token HTTP) and the MCP news tools. All verification lives here: payload shape, UTF-8, C0 strip, the
 * TEXT byte cap and the md5 optimistic lock.
 */
class NewsTranslationService
{
    /** MySQL TEXT column cap for publish_content, in BYTES (not characters). */
    public const PUBLISH_CONTENT_MAX_BYTES = 65535;

    /**
     * The fields the workflow needs: language/is_translated (translate or not), platform (science vs publicistic),
     * date/dateFormatted, and `lock`, an md5 of publish_content that update() checks. Null when not found.
     */
    public function show(int $id): ?array
    {
        $news = News::find($id);
        if ($news === null) {
            return null;
        }

        return [
            'id' => $news->id,
            'publish_title' => $news->publish_title,
            'publish_content' => $news->publish_content,
            'platform' => $news->platform,
            'language' => $news->language,
            'is_translated' => (bool) $news->is_translated,
            'date' => optional($news->date)->format('Y-m-d'),
            'dateFormatted' => optional($news->date)->translatedFormat('j F Y'),
            'lock' => md5((string) $news->publish_content),
        ];
    }

    /**
     * Writes the corrected translation. $input: title, content, lock, optional cycles and outcome; a bad shape throws
     * ValidationException. Returns [HTTP status, body]: 422 bad UTF-8 or over the byte cap, 404 not found, 409 lock
     * failed, 200 saved. Uses save(), so the News observer refreshes the Telegram caption.
     */
    public function update(int $id, array $input, array $logContext = []): array
    {
        $data = Validator::validate($input, [
            'title' => 'required|string|max:1000',
            'content' => 'required|string',
            'lock' => 'required|string|size:32',
            'cycles' => 'nullable|integer|min:0|max:64',
            'outcome' => 'nullable|string|max:64',
        ]);

        // Reject malformed UTF-8 before it can reach the Telegram caption or the
        // public site, then strip C0 control bytes (keeping \t \n \r) that have no
        // place in article text and would corrupt JSON/Telegram payloads.
        if (!mb_check_encoding($data['title'], 'UTF-8') || !mb_check_encoding($data['content'], 'UTF-8')) {
            return [422, ['error' => 'title/content must be valid UTF-8']];
        }
        $title = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $data['title']);
        $content = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $data['content']);

        // Byte-cap guard: validate BYTES, not characters — Ukrainian is ~2 bytes/char
        // in UTF-8, so a character-count check would let ~131 KB into a 64 KB column.
        $bytes = strlen($content);
        if ($bytes > self::PUBLISH_CONTENT_MAX_BYTES) {
            return [422, [
                'error' => 'content exceeds TEXT column byte cap',
                'bytes' => $bytes,
                'max' => self::PUBLISH_CONTENT_MAX_BYTES,
            ]];
        }

        $news = News::find($id);
        if ($news === null) {
            return [404, ['error' => 'not found']];
        }

        // Optimistic lock: reject if publish_content changed since the read.
        // md5 is computed in PHP on both ends so charset/collation can't diverge.
        if (md5((string) $news->publish_content) !== $data['lock']) {
            return [409, ['error' => 'optimistic lock failed — publish_content changed since read']];
        }

        $news->publish_title = $title;
        $news->publish_content = $content;
        $news->is_translated = true;
        $news->is_deep = true;
        $news->is_deepest = true;
        $news->is_auto = false;
        if (array_key_exists('cycles', $data) && $data['cycles'] !== null) {
            $news->analysis_count = $data['cycles'];
        }
        $news->save();

        Log::info('translation-qa writeback: ' . json_encode([
            'id' => $news->id,
            'cycles' => $data['cycles'] ?? null,
            'outcome' => $data['outcome'] ?? null,
            'bytes' => $bytes,
        ] + $logContext, JSON_UNESCAPED_UNICODE));

        return [200, [
            'ok' => true,
            'id' => $news->id,
            'content_md5' => md5($content),
            'bytes' => $bytes,
            'analysis_count' => $news->analysis_count,
        ]];
    }
}
