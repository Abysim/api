<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\NewsReview;
use App\Helpers\FileHelper;
use App\Http\Controllers\Controller;
use App\Models\News;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * The review page's image for news whose media is a Telegram file URL: that URL carries the bot token, so the
 * server fetches it and the browser only sees this admin route (behind the panel's login).
 */
class NewsReviewImageController extends Controller
{
    public function __invoke(News $news): Response
    {
        abort_unless(NewsReview::isTelegramFileUrl($news->media), 404);

        try {
            $response = Http::timeout(10)->get($news->media);
        } catch (\Throwable) {
            abort(502);
        }
        $body = $response->successful() ? $response->body() : '';
        $mime = $body !== '' ? FileHelper::getMimeType($body) : '';
        // Raster images only: an SVG from this origin could run script when opened.
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true), 502);

        return response($body, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
