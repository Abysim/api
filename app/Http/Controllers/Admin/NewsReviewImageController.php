<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\NewsReview;
use App\Helpers\FileHelper;
use App\Http\Controllers\Controller;
use App\Models\News;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * The review page's image for news whose media is a Telegram file URL: that URL carries the bot token, so the
 * server fetches it and the browser only sees this admin route (behind the panel's login).
 *
 * Errors are empty responses, never abort(): with APP_DEBUG on, the debug page would show the bound News (and
 * the token in its media). The file is kept on disk (CACHE_DIR, one file per news id and media URL), so a
 * card is not a Telegram request each time.
 */
class NewsReviewImageController extends Controller
{
    public const CACHE_DIR = 'app/news-review-images';

    private const TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /** Cached files older than this are removed when a new file is written. */
    private const MAX_AGE = 14 * 86400;

    public function __invoke(News $news): Response
    {
        $media = (string) $news->media;
        if (!NewsReview::isTelegramFileUrl($media) || !str_starts_with(strtolower($media), 'https://')) {
            return response('', 404);
        }

        $path = self::cachePath($news->id, $media);
        $body = is_file($path) ? (string) @file_get_contents($path) : '';
        if ($body === '') {
            try {
                $response = Http::timeout(10)->get($media);
                $body = $response->successful() ? $response->body() : '';
            } catch (\Throwable) {
                $body = '';
            }
            // Raster images only: an SVG from this origin could run script when opened.
            if ($body === '' || !in_array(FileHelper::getMimeType($body), self::TYPES, true)) {
                return response('', 502);
            }
            self::store($news->id, $path, $body);
        }

        $mime = FileHelper::getMimeType($body);
        if (!in_array($mime, self::TYPES, true)) {
            return response('', 502);
        }

        return response($body, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function cachePath(int $id, string $media): string
    {
        return storage_path(self::CACHE_DIR . '/' . $id . '-' . md5($media));
    }

    /** Writes the file and drops this item's older files (media changed) and files past MAX_AGE. */
    private static function store(int $id, string $path, string $body): void
    {
        try {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                if ($file !== $path && (str_starts_with(basename($file), $id . '-') || filemtime($file) < time() - self::MAX_AGE)) {
                    @unlink($file);
                }
            }
            file_put_contents($path, $body, LOCK_EX);
        } catch (\Throwable $e) {
            Log::warning('News review image cache: ' . $e->getMessage());
        }
    }
}
