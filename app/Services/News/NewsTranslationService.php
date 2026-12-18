<?php

namespace App\Services\News;

use App\Enums\NewsStatus;
use App\Mcp\Secrets;
use App\Models\News;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Read and write an article's translation for the translation-QA workflow, shared by NewsTranslationController
 * (bearer-token HTTP) and the MCP news tools. All verification lives here: payload shape, UTF-8, C0 strip, the
 * TEXT byte cap and the md5 optimistic lock.
 */
class NewsTranslationService
{
    /** MySQL TEXT column cap for publish_content, in BYTES (not characters). */
    public const PUBLISH_CONTENT_MAX_BYTES = 65535;

    public const BACKUP_DAYS = 30;

    /**
     * Cleaned news in review that still need translation or translation QA: not Ukrainian, not yet translated and
     * through the deepest analysis (the bot's ✅Approve condition, which a translation-QA save also sets), not on the
     * bot's auto translation and with no queued job. Oldest first.
     */
    public function queue(int $limit): array
    {
        $jobs = DB::table('jobs')->pluck('payload');
        $items = News::select(['id', 'created_at', 'platform', 'language', 'title', 'publish_title', 'is_translated'])
            ->where('status', NewsStatus::PENDING_REVIEW->value)
            ->where('is_content_cleaned', true)
            ->where('is_auto', false)
            ->where('language', '!=', 'uk')
            ->where(fn ($q) => $q->where('is_translated', false)->orWhere('is_deepest', false))
            ->orderBy('id')
            ->get()
            ->reject(fn (News $m) => $jobs->contains(fn ($payload) => str_contains($payload, "i:{$m->id};")))
            ->values();

        return [
            'waiting' => $items->count(),
            'items' => $items->take($limit)->map(fn (News $m) => [
                'id' => $m->id,
                'title' => $m->publish_title ?: $m->title,
                'language' => $m->language,
                'platform' => $m->platform,
                'is_translated' => (bool) $m->is_translated,
                'created_at' => (string) $m->created_at,
            ])->all(),
        ];
    }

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

    /** The review keyboard's button that sends an item to publication: 📤Publish for articles, ✅Approve otherwise. */
    public const PUBLISH_ACTIONS = ['publishArticle', 'approve'];

    /**
     * Writes the corrected translation. $input: title, content, lock, optional cycles and outcome, and publish; a bad
     * shape throws ValidationException. Returns [HTTP status, body]: 422 bad UTF-8 or over the byte cap, 404 not found,
     * 409 lock failed, 200 saved. Uses save(), so the News observer refreshes the Telegram caption.
     *
     * With publish true, a successful save then presses the bot's button that sends the item to publication
     * (publish()); its result is in the body's `published`. Nothing is pressed when the save fails.
     */
    public function update(int $id, array $input, array $logContext = [], bool $backup = false): array
    {
        $data = Validator::validate($input, [
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'lock' => 'required|string|size:32',
            'cycles' => 'nullable|integer|min:0|max:64',
            'outcome' => 'nullable|string|max:64',
            'publish' => 'nullable|boolean',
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

        if ($backup && $news->is_translated && !$this->backup($news)) {
            return [500, ['error' => 'could not back up the current translation, nothing saved']];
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
            ...(!empty($data['publish']) ? ['published' => $this->publish($news, $logContext, $data['outcome'] ?? null)] : []),
        ]];
    }

    /**
     * Presses the review keyboard's ✅Approve or 📤Publish button, whichever the bot shows for the item now, as the
     * bot's callback does (NewsReviewKeyboard::press). Only from status 3 (in review): while a job is processing the
     * item (status 10) it would set the status back to 3 later and the approval would be lost. Never for a capped
     * (not converged) QA run. The translation is already saved, so a failure is reported, not thrown.
     */
    public function publish(News $news, array $logContext = [], ?string $outcome = null): array
    {
        $news->refresh();
        $action = null;
        $refused = null;
        if ($outcome === 'capped') {
            $refused = 'the QA run did not converge (outcome capped): saved, not published';
        } elseif ($news->status !== NewsStatus::PENDING_REVIEW) {
            $refused = "the item is not in review (status {$news->status->value}): saved, not published";
        } else {
            $action = array_values(array_intersect(self::PUBLISH_ACTIONS, NewsReviewKeyboard::actions($news)))[0] ?? null;
            $refused = $action === null ? 'no Approve or Publish button in this state: saved, not published' : null;
        }
        if ($refused !== null) {
            $result = ['action' => null, 'status' => $news->status->value, 'ok' => false, 'error' => $refused];
        } else {
            try {
                NewsReviewKeyboard::press($news, $action);
                $news->refresh();
                $done = $news->status === ($action === 'approve' ? NewsStatus::APPROVED : NewsStatus::PUBLISHED);
                $result = ['action' => $action, 'status' => $news->status->value, 'ok' => $done]
                    + ($done ? [] : ['error' => 'the status did not change']);
            } catch (Throwable $e) {
                $result = ['action' => $action, 'status' => $news->fresh()?->status->value, 'ok' => false, 'error' => Secrets::scrub($e->getMessage())];
            }
        }

        Log::info('translation-qa publish: ' . json_encode(['id' => $news->id] + $result + $logContext, JSON_UNESCAPED_UNICODE));

        return $result;
    }

    /**
     * Saves an existing translation to storage/app/translation-backup/<id>-<time>.json before it is overwritten,
     * and deletes backups older than BACKUP_DAYS.
     */
    private function backup(News $news): bool
    {
        $dir = storage_path('app/translation-backup');
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        foreach (glob("$dir/*.json") ?: [] as $old) {
            if (filemtime($old) < time() - self::BACKUP_DAYS * 86400) {
                @unlink($old);
            }
        }
        $json = json_encode([
            'id' => $news->id,
            'saved_at' => now()->toDateTimeString(),
            'publish_title' => $news->publish_title,
            'publish_content' => $news->publish_content,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json !== false && file_put_contents("$dir/{$news->id}-" . now()->format('Ymd-His') . '.json', $json) === strlen($json);
    }
}
