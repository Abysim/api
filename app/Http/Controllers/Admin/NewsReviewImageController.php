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
 * The review page's image for news whose media URL holds a secret (the bot token of a Telegram file URL, a key in
 * the query): the server fetches it and the browser only sees this admin route (behind the panel's login). Only
 * https, no redirects, and (other than Telegram's own host) only hosts on public addresses.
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
        $media = trim((string) $news->media);
        if (!NewsReview::isProxiedImage($media) || !self::isPublicHost((string) parse_url($media, PHP_URL_HOST))) {
            return response('', 404);
        }

        $path = self::cachePath($news->id, $media);
        $body = is_file($path) ? (string) @file_get_contents($path) : '';
        if ($body === '') {
            try {
                $response = Http::timeout(10)->withOptions(['allow_redirects' => false])->get($media);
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

    /** Telegram's API host, or a host whose every address is public (not a private, loopback or reserved one). */
    public static function isPublicHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === 'api.telegram.org') {
            return true;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return $ips !== [];
    }

    /**
     * Writes the file (to a temporary name, then renamed, so a parallel request never reads half a file) and drops
     * this item's older files (media changed) and files past MAX_AGE.
     */
    private static function store(int $id, string $path, string $body): void
    {
        try {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                // Another request's file being written is left alone unless it was abandoned an hour ago.
                if (str_ends_with($file, '.tmp')) {
                    if (@filemtime($file) < time() - 3600) {
                        @unlink($file);
                    }
                    continue;
                }
                if ($file !== $path && (str_starts_with(basename($file), $id . '-') || @filemtime($file) < time() - self::MAX_AGE)) {
                    @unlink($file);
                }
            }
            $tmp = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (file_put_contents($tmp, $body) === strlen($body)) {
                rename($tmp, $path);
            } else {
                @unlink($tmp);
            }
        } catch (\Throwable $e) {
            Log::warning('News review image cache: ' . $e->getMessage());
        }
    }
}
