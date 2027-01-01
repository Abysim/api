<?php

namespace App\Helpers;

use App\Mcp\Secrets;
use App\Models\AiUsage;
use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Exception;
use Longman\TelegramBot\Request;
use OpenAI\Laravel\Facades\OpenAI;

class FileHelper
{
    /** The most read of a reply, unpacked: a page's text, and an image (the server has 128 MB for the whole process). */
    public const MAX_PAGE_BYTES = 10 * 1024 * 1024;
    public const MAX_IMAGE_BYTES = 25 * 1024 * 1024;

    private const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    /**
     * A request for something from outside: it breaks off (cURL error 23) once the reply, unpacked, is longer than
     * $maxBytes, and isn't redirected to an address isPublicUrl() refuses.
     */
    public static function request(int $timeout, int $maxBytes): PendingRequest
    {
        $handler = \GuzzleHttp\Utils::chooseHandler();

        return Http::timeout($timeout)
            ->withOptions([
                // isPublicUrl() looks at the IPv4 addresses, so no others are used.
                'force_ip_resolve' => 'v4',
                'allow_redirects' => ['on_redirect' => function ($request, $response, $uri) {
                    if (!self::isPublicUrl((string) $uri)) {
                        throw new PrivateAddressException('Redirected to an address that is not fetched');
                    }
                }],
            ])
            ->setHandler(function ($request, array $options) use ($handler, $maxBytes) {
                $options['sink'] = new DroppingStream(Utils::streamFor(fopen('php://temp', 'w+')), $maxBytes);

                return $handler($request, $options);
            });
    }

    /**
     * Whether the server may fetch this address: http(s) on a host outside, not this machine, a private network or a
     * file here. A host that doesn't resolve passes: the request then fails by itself.
     */
    public static function isPublicUrl(?string $url): bool
    {
        try {
            $uri = new Uri(trim((string) $url));
        } catch (\InvalidArgumentException) {
            return false;
        }
        $host = $uri->getHost();
        if (!in_array($uri->getScheme(), ['http', 'https'], true) || $host === '') {
            return false;
        }
        // cURL reads a host written in other letters, so it is checked the way cURL reads it.
        if (preg_match('/[^\x21-\x7e]/', $host)) {
            $host = (string) idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        }
        $host = rtrim(strtolower($host), '.');
        // Only a name with a dot or a plain IPv4 address: not an IPv6 one, %-codes, 0x7f.1 or 2130706433 (cURL reads
        // both as 127.0.0.1), nor *.localhost, which cURL never looks up.
        if (
            !preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/D', $host)
            || str_ends_with($host, '.localhost')
            || (preg_match('/\.(\d+|0x[0-9a-f]*)$/D', $host) && !filter_var($host, FILTER_VALIDATE_IP))
        ) {
            return false;
        }
        // Our own address, wherever it points on the server itself.
        $own = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if ($host === $own && !filter_var($own, FILTER_VALIDATE_IP)) {
            return true;
        }
        foreach (gethostbynamel($host) ?: [] as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Fetches an address (never a file of ours: isPublicUrl()).
     *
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
        if (!self::isPublicUrl($url)) {
            throw new \InvalidArgumentException('Only http/https URLs are supported, on a public host');
        }
        $maxBytes = $isBinary ? self::MAX_IMAGE_BYTES : self::MAX_PAGE_BYTES;

        try {
            $res = self::request(4, $maxBytes)
                ->withHeaders(['User-Agent' => self::USER_AGENT])
                ->get($url);
            if ($res->status() >= 400) {
                throw new Exception($res->body());
            }
        } catch (PrivateAddressException $e) {
            // The scrapers would follow the redirect into their own network.
            throw $e;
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
                $res = self::request(30, $maxBytes)->get(config('scraper.url'), $params);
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

    /**
     * The image types taken from outside, with the extension a file of that type is saved under: raster only, so an SVG
     * (which can carry scripts) never gets into the public folder, on the same address as /admin.
     */
    public const IMAGE_EXTENSIONS = [
        'image/jpeg' => 'jpeg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
    ];

    /** The extension to save an image under, going by its content; null when it isn't one of IMAGE_EXTENSIONS. */
    public static function imageExtension(string $file): ?string
    {
        return self::IMAGE_EXTENSIONS[self::getMimeType($file)] ?? null;
    }

    /**
     * Fetches an image through our own VPS scraper in raw mode (curl-impersonate with a Chrome TLS fingerprint).
     * The scraper doesn't pass on the source's HTTP status, so a 403/404 page arrives as 200 with HTML: only a
     * non-empty body that is a raster image (IMAGE_EXTENSIONS) counts. Returns null on any failure (busy 503, error, not an image), so the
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
            $res = self::request(15, self::MAX_IMAGE_BYTES)->get($vpsUrl, [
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
        if (!isset(self::IMAGE_EXTENSIONS[$mime])) {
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

                $result = self::plainCaption((string) ($response->choices[0]->message->content ?? ''));
            } catch (Exception $e) {
                Log::error($imagePath . ': image description fail: ' . $e->getMessage());
            }

            if (!empty($result)) {
                break;
            }
        }

        return $result;
    }

    /**
     * A caption as plain text without links: the model also reads what is written in the picture. It is asked for 300
     * characters, a little more passes whole.
     */
    private static function plainCaption(string $text): string
    {
        // Not strip_tags(): it drops everything after a bare "<" ("under <3 kg").
        $text = preg_replace(['#</?[a-z!][^<>]*>#iu', '#(?:https?://|www\.)[^\s«»„“”"<>]+#iu'], '', $text) ?? '';

        return Str::limit(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 400, '…');
    }

    /** Telegram's address of a bot file: it holds the bot's token, so it is never stored, shown or sent anywhere. */
    public static function isTelegramFileUrl(?string $url): bool
    {
        return (bool) preg_match('#^\s*[a-z]*:?/*api\.telegram\.org/file/bot#i', (string) $url);
    }

    /**
     * The largest of a Telegram message's photo sizes, as the file's contents. The address it is loaded from holds the
     * bot's token, so callers get only the file. Null when there is no photo or Telegram doesn't give it.
     */
    public static function getTelegramPhoto(array $photos): ?string
    {
        $photo = null;
        foreach ($photos as $p) {
            if ($photo === null || $p->getFileSize() > $photo->getFileSize()) {
                $photo = $p;
            }
        }
        if ($photo === null) {
            return null;
        }

        try {
            $response = Request::getFile(['file_id' => $photo->getFileId()]);
            if (!$response->isOk()) {
                throw new Exception((string) $response->getDescription());
            }
            $file = Http::timeout(10)
                ->get('https://api.telegram.org/file/bot' . config('telegram.bot.api_token') . '/' . $response->getResult()->getFilePath())
                ->throw()
                ->body();
        } catch (Exception $e) {
            Log::error('Telegram photo not loaded: ' . Secrets::scrub($e->getMessage()));

            return null;
        }

        return $file === '' ? null : $file;
    }
}
