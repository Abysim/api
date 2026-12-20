<?php

namespace App\Helpers;

use App\Mcp\Secrets;
use App\Models\AiUsage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;
use Longman\TelegramBot\Request;
use OpenAI\Laravel\Facades\OpenAI;

class FileHelper
{
    /**
     * @param string $url
     * @param bool $isBinary
     * @param bool $useVps For binary fetches, try the VPS scraper before ScraperAPI. A caller that retries can
     *                     pass false on later tries, so each retry doesn't add the VPS timeout again.
     *
     * @return string
     * @throws \InvalidArgumentException
     * @throws Exception
     */
    public static function getUrl(string $url, bool $isBinary = false, bool $useVps = true): string
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https', null], true)) {
            throw new \InvalidArgumentException('Only http/https URLs are supported');
        }

        if ($scheme === null) {
            if (File::isFile($url)) {
                return File::get($url);
            }
            throw new \InvalidArgumentException('Only http/https URLs are supported');
        }

        try {
            $res = Http::timeout(4)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'])
                ->get($url);
            if ($res->status() >= 400) {
                throw new Exception($res->body());
            }
        } catch (Exception $e) {
            $error = Secrets::scrub($e->getMessage());
            Log::warning('Failed get URL without scraper: ' . $error);

            // A URL that carries a secret (the Telegram bot token in a file URL, a ?token= or key= value) never goes
            // to the VPS scraper (it would land in its logs) or to ScraperAPI, a third-party service.
            if (Secrets::scrub($url) !== $url) {
                throw new Exception($error, 0);
            }

            if ($isBinary && $useVps) {
                $body = self::getImageViaVps($url);
                if ($body !== null) {
                    return $body;
                }
            }

            $params = [
                'api_key' => config('scraper.key'),
                'url' => $url,
                'country_code' => 'eu',
                'device_type' => 'desktop',
            ];
            if ($isBinary) {
                $params['binary_target'] = true;
            }

            try {
                $res = Http::timeout(30)->get(config('scraper.url'), $params);
            } catch (Exception $e) {
                // A timeout's message holds the request URL with the ScraperAPI key.
                throw new Exception(Secrets::scrub($e->getMessage()), 0);
            }
            Log::info('Response code: ' . $res->status());
            if ($res->status() >= 400) {
                throw new Exception(Secrets::scrub($res->body()));
            }
        }

        return $res->body();
    }

    /** Image types taken from the VPS scraper: raster only, so an SVG (which can carry scripts) never gets in. */
    private const VPS_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /**
     * Fetches an image through our own VPS scraper in raw mode (curl-impersonate with a Chrome TLS fingerprint).
     * The scraper doesn't pass on the source's HTTP status, so a 403/404 page arrives as 200 with HTML: only a
     * non-empty body that is a raster image (VPS_IMAGE_TYPES) counts. Returns null on any failure (busy 503, error, not an image), so the
     * caller goes on to the next step.
     */
    private static function getImageViaVps(string $url): ?string
    {
        $vpsUrl = config('scraper.vps_url');
        $vpsKey = config('scraper.vps_key');
        if (empty($vpsUrl) || empty($vpsKey)) {
            return null;
        }

        try {
            $res = Http::timeout(15)->get($vpsUrl, [
                'api_key' => $vpsKey,
                'url' => $url,
                'raw' => 'true',
            ]);
        } catch (Exception $e) {
            Log::warning('VPS scraper failed: ' . Secrets::scrub($e->getMessage()));

            return null;
        }

        $body = $res->body();
        if (!$res->successful() || $body === '') {
            Log::warning('VPS scraper failed: HTTP ' . $res->status());

            return null;
        }

        $mime = self::getMimeType($body);
        if (!in_array($mime, self::VPS_IMAGE_TYPES, true)) {
            Log::warning('VPS scraper returned ' . $mime . ', not a raster image');

            return null;
        }

        Log::info('Got image via VPS scraper: ' . $mime);

        return $body;
    }

    public static function getMimeType(string $file): string
    {
        $fh = fopen('php://memory', 'w+b');
        fwrite($fh, $file);
        $result = mime_content_type($fh);
        fclose($fh);

        return $result;
    }

    public static function generateImageCaption(string $imagePath, string $language, $isDeep = false): string
    {
        $result = '';

        for ($i = 0; $i < 4; $i++) {
            try {
                $params = [
                    'model' => $isDeep ? 'gpt-6-astra' : 'gpt-5.6-terra',
                    'messages' => [
                        ['role' => 'user', 'content' => [
                            [
                                'type' => 'text',
                                'text' => "Generate the image caption for visually impaired people, focusing solely on evident visual elements such as colours, shapes, objects, and any discernible text without mentioning the image (do not use wording `at image`, `on picture`, etc.). Do not include what is missing, additional descriptions, interpretations, or assumptions not explicitly visible in the image. Limit the output to 300 characters. Write the caption in the following language: $language"
                            ],
                            [
                                'type' => 'image_url',
                                'image_url' => [
                                    'url' => 'data:image/jpeg;base64,' . base64_encode(File::get($imagePath)),
                                ]
                            ],
                        ]]
                    ]
                ];

                $response = OpenAI::chat()->create($params);
                if ($isDeep && isset($response->usage->totalTokens)) {
                    AiUsage::firstOrCreate(['date' => now()->format('Y-m-d')])
                        ->increment('total_tokens', $response->usage->totalTokens);
                }

                Log::info($imagePath . ': image description : ' . json_encode($response, JSON_UNESCAPED_UNICODE));

                if (!empty($response->choices[0]->message->content)) {
                    $result = $response->choices[0]->message->content;
                }
            } catch (Exception $e) {
                Log::error($imagePath . ': image description fail: ' . $e->getMessage());
            }

            if (!empty($result)) {
                break;
            }
        }

        return $result;
    }

    public static function getTelegramPhotoUrl(array $photos): ?string
    {
        $photoUrl = null;

        $baseUrl = 'https://api.telegram.org/file/bot' . config('telegram.bot.api_token');
        $maxSize = 0;
        foreach ($photos as $p) {
            if ($p->getFileSize() > $maxSize) {
                $maxSize = $p->getFileSize();
                $photo = $p;
            }
        }

        if (!empty($photo)) {
            $filePath = Request::getFile(['file_id' => $photo->getFileId()])->getResult()->getFilePath();

            $photoUrl = $baseUrl . '/'. $filePath;
        }

        return $photoUrl;
    }
}
