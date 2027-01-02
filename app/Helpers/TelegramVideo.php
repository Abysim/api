<?php

namespace App\Helpers;

use App\Mcp\Secrets;
use Exception;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Longman\TelegramBot\Entities\Entity;
use Longman\TelegramBot\Entities\Message;
use Longman\TelegramBot\Request;

/**
 * A video of a Telegram channel post as a media item for the classes that post to social networks. Also a GIF, which
 * Telegram sends as an mp4, a round video message and a video sent as a file.
 *
 * The file is streamed to a folder that isn't public and stays there for a day. Only a network that shows a video from
 * an address instead of taking the file gets a public copy, which then has to stay for as long as the post.
 */
class TelegramVideo
{
    /** Telegram gives a bot files of up to 20 MB. */
    public const MAX_BYTES = 20 * 1024 * 1024;

    private const EXTENSIONS = [
        'video/mp4' => 'mp4',
        'video/quicktime' => 'mov',
        'video/webm' => 'webm',
        'video/mpeg' => 'mpeg',
        'video/x-matroska' => 'mkv',
        'image/gif' => 'gif',
    ];

    /** What browsers play from an address. */
    private const PLAYABLE = ['video/mp4', 'video/quicktime', 'video/webm'];

    /** With the preview's 10 s a video is there or given up after 110 s. */
    private const VIDEO_TRIES = 2;

    private const VIDEO_TIMEOUT = 50;

    private const PREVIEW_TIMEOUT = 10;

    private const KEEP_HOURS = 24;

    /** The post's video as Telegram describes it, null when the post has none. */
    public static function find(Message $post): ?Entity
    {
        return match ($post->getType()) {
            'video' => $post->getVideo(),
            'animation' => $post->getAnimation(),
            'video_note' => $post->getVideoNote(),
            'document' => str_starts_with((string) $post->getDocument()->getProperty('mime_type'), 'video/') ? $post->getDocument() : null,
            default => null,
        };
    }

    /**
     * What is known about the video before its file is loaded.
     *
     * @return array{type: string, link: ?string}
     */
    public static function describe(Message $post): array
    {
        return ['type' => 'video', 'link' => self::link($post)];
    }

    /**
     * The media item. Its `path` is null when Telegram doesn't give the file (the reason is in the log): then only the
     * link to the post can go out.
     *
     * @return array{type: string, link: ?string, path: ?string, mime: string, width: int, height: int, gif: bool, preview: ?string}
     */
    public static function load(Message $post): array
    {
        $video = self::find($post);
        $preview = self::preview($video);
        $mime = strtolower((string) $video->getProperty('mime_type', 'video/mp4'));
        $item = self::describe($post) + [
            'path' => null,
            'mime' => $mime,
            // For the proportions: a round video message has only its side's length, a file only its preview's size.
            'width' => (int) ($video->getProperty('width') ?? $video->getProperty('length') ?? $preview['width'] ?? 0),
            'height' => (int) ($video->getProperty('height') ?? $video->getProperty('length') ?? $preview['height'] ?? 0),
            'gif' => $post->getType() === 'animation',
            'preview' => null,
        ];

        $id = $post->getMessageId();
        $size = (int) $video->getProperty('file_size', 0);
        if ($size > self::MAX_BYTES) {
            Log::warning("$id: the video has $size bytes, Telegram gives a bot only " . self::MAX_BYTES);

            return $item;
        }

        self::prune();
        $name = $id . '-' . Str::lower(Str::random(12));
        $file = $name . '.' . (self::EXTENSIONS[$mime] ?? 'mp4');
        $item['path'] = self::download($id, $video->getProperty('file_id'), $file, self::VIDEO_TRIES, self::VIDEO_TIMEOUT);
        if ($item['path'] !== null && $preview !== null) {
            $item['preview'] = self::download($id, $preview['file_id'], $name . '.jpg', 1, self::PREVIEW_TIMEOUT);
        }

        return $item;
    }

    /**
     * Copies the item's file to the public folder and returns the copy's address. Null when there is no file, when
     * browsers don't play its format or when it can't be copied.
     */
    public static function publish(array $item): ?string
    {
        $path = $item['path'] ?? null;
        if (empty($path)) {
            return null;
        }
        if (!in_array($item['mime'], self::PLAYABLE)) {
            Log::warning(basename($path) . ': browsers do not play ' . $item['mime'] . ' from an address');

            return null;
        }

        $name = 'telegram/videos/' . basename($path);
        $copy = storage_path('app/public/' . $name);

        // Under another name until it is complete: a copy cut short by a full disk must not pass for a good one next time.
        $part = $copy . '.' . Str::lower(Str::random(6)) . '.part';

        try {
            File::makeDirectory(dirname($copy), 0755, true, true);
            if (!File::isFile($copy) && !(File::copy($path, $part) && File::move($part, $copy))) {
                throw new Exception('not copied');
            }
        } catch (Exception $e) {
            Log::error('Public copy of a video failed: ' . $e->getMessage());
            File::delete($part);

            return null;
        }

        return asset(Storage::url($name));
    }

    /** The post's public address. A private channel has none that others can open. */
    private static function link(Message $post): ?string
    {
        $channel = $post->getChat()->getUsername();

        return empty($channel) ? null : 'https://t.me/' . $channel . '/' . $post->getMessageId();
    }

    /** The picture that stands for the video: its cover if the author has set one, otherwise Telegram's small frame. */
    private static function preview(Entity $video): ?array
    {
        $sizes = $video->getProperty('cover') ?: [$video->getProperty('thumbnail')];
        $sizes = array_filter($sizes, static fn ($size) => !empty($size['file_id']));
        usort($sizes, static fn ($a, $b) => ($b['width'] ?? 0) <=> ($a['width'] ?? 0));

        return $sizes[0] ?? null;
    }

    private static function download(int $messageId, string $fileId, string $name, int $tries, int $timeout): ?string
    {
        $path = self::folder() . '/' . $name;
        // Forced: an album's videos come at once, and another job may make the folder first.
        File::makeDirectory(self::folder(), 0755, true, true);

        for ($i = 1; $i <= $tries; $i++) {
            try {
                $file = Request::getFile(['file_id' => $fileId]);
                if (!$file->isOk()) {
                    throw new Exception((string) $file->getDescription());
                }

                // Not Request::downloadFile(): it has no time limit, and a hanging download would take the post with it.
                Http::timeout($timeout)
                    ->sink($path)
                    ->get('https://api.telegram.org/file/bot' . config('telegram.bot.api_token') . '/' . $file->getResult()->getFilePath())
                    ->throw();

                clearstatcache(true, $path);
                if (File::isFile($path) && File::size($path) > 0) {
                    return $path;
                }

                throw new Exception('empty file');
            } catch (Exception $e) {
                // The file's address holds the bot's token.
                Log::warning("$messageId: $name not loaded, try $i: " . Secrets::scrub($e->getMessage()));
            }
        }

        File::delete($path);

        return null;
    }

    /** Deletes the files of earlier posts: by now every network has got them. */
    private static function prune(): void
    {
        foreach (File::glob(self::folder() . '/*') as $file) {
            if (File::isFile($file) && File::lastModified($file) < time() - self::KEEP_HOURS * 3600) {
                File::delete($file);
            }
        }
    }

    private static function folder(): string
    {
        return storage_path('app/telegram-videos');
    }
}
