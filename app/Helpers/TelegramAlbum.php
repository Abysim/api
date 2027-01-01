<?php

namespace App\Helpers;

use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Longman\TelegramBot\Entities\Message;

/**
 * An album of a Telegram channel. Telegram sends its items as posts of their own, each is loaded by a job of its own, and
 * the jobs meet in the cache. The item that came first is the album's head: its job waits for the others and publishes
 * the whole album.
 *
 * The bot adds an item as soon as its update comes, not when its job starts, so the head also waits for the items whose
 * jobs are still in the queue.
 */
class TelegramAlbum
{
    /** Kept for longer than the queue can hold up an item. After that a late item would be an album of its own. */
    private const TTL = 3600;

    private function __construct(private readonly string $key, private readonly Message $post)
    {
    }

    /** The album the post is an item of, null when it's a post of its own. */
    public static function of(Message $post): ?self
    {
        $id = $post->getMediaGroupId();

        return empty($id) ? null : new self('telegram:album:' . $id, $post);
    }

    /**
     * Adds the post with what is known before its file is loaded. Changes nothing when it's there already or when the
     * album is out.
     *
     * @throws Exception
     */
    public function add(): void
    {
        $this->change(fn (array $album) => empty($album['isOut']) ? $this->withPost($album) : $album);
    }

    /**
     * Gives the album the post's loaded file, or `path` null when there is none.
     *
     * @return bool false when the album has gone out without this post
     * @throws Exception
     */
    public function fill(array $item): bool
    {
        $isLate = false;
        $this->change(function (array $album) use ($item, &$isLate) {
            $id = $this->post->getMessageId();
            $isLate = !empty($album['isOut']) && !isset($album['items'][$id]);
            $album = $this->withPost($album);
            $album['items'][$id] = $item + $album['items'][$id];

            return $album;
        });

        return !$isLate;
    }

    public function getHead(): ?int
    {
        return $this->get()['head'] ?? null;
    }

    public function isHead(): bool
    {
        return $this->getHead() === $this->post->getMessageId();
    }

    /** True when no item waits for its file any more. */
    public function isLoaded(): bool
    {
        foreach ($this->get()['items'] ?? [] as $item) {
            if (!array_key_exists('path', $item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Takes the album to publish it. A photo without a file is left out, a video stays: at least its link can be posted.
     * Only the first call gets the items, so an album can't go out twice.
     *
     * @return array{0: string, 1: array} the album's text and its items in the order of their posts
     * @throws Exception
     */
    public function take(): array
    {
        $text = '';
        $items = [];
        $this->change(function (array $album) use (&$text, &$items) {
            if (!empty($album['isOut'])) {
                return $album;
            }

            $items = $album['items'] ?? [];
            ksort($items);

            // The caption of the first item that has one, also when its file is missing. On another item than the first
            // it also stays as that item's own.
            foreach ($items as $id => $item) {
                if (!empty($item['text'])) {
                    $text = $item['text'];
                    if ($id === array_key_first($items)) {
                        $items[$id]['text'] = '';
                    }

                    break;
                }
            }

            $items = array_filter($items, $this->canGoOut(...), ARRAY_FILTER_USE_BOTH);

            return ['isOut' => true, 'items' => $items] + $album;
        });

        return [$text, $items];
    }

    private function canGoOut(array $item, int $id): bool
    {
        $isVideo = ($item['type'] ?? null) === 'video';
        if (!array_key_exists('path', $item)) {
            Log::warning($id . ': not loaded in time, the album goes out ' . ($isVideo ? 'with a link to this video' : 'without this photo'));
        }

        return $isVideo || !empty($item['path']);
    }

    private function withPost(array $album): array
    {
        $id = $this->post->getMessageId();
        $album['head'] ??= $id;
        $album['items'][$id] ??= ['text' => $this->post->getCaption()]
            + (TelegramVideo::find($this->post) ? TelegramVideo::describe($this->post) : []);

        return $album;
    }

    private function get(): array
    {
        return Cache::get($this->key) ?? [];
    }

    /**
     * In one step, so that two items that come at once don't overwrite each other.
     *
     * @throws Exception
     */
    private function change(callable $change): void
    {
        try {
            Cache::lock($this->key . ':lock', 10)->block(15, fn () => Cache::put($this->key, $change($this->get()), self::TTL));
        } catch (LockTimeoutException) { // has no message
            throw new Exception('The album ' . $this->key . ' is locked by another item');
        }
    }
}
