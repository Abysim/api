<?php
/**
 * @package App
 * @author Abysim <abysim@whitelion.me>
 */

namespace App;

use App\Helpers\TelegramVideo;
use App\Models\FediverseConnection;
use App\Models\Post;
use App\Models\PostForward;
use Exception;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

class Fediverse extends Social
{
    /**
     * The first Friendica release whose API takes video files. Older ones answer with an error, but show a video from
     * its address in a [video] tag.
     */
    const FRIENDICA_WITH_VIDEO_UPLOAD = '2024.08';

    /**
     * Seconds for uploading all the videos of a post: the post must be out before the queue's retry_after (300)
     */
    const VIDEO_TIME_LIMIT = 200;

    /**
     * @var FediverseConnection
     */
    protected FediverseConnection $connection;

    /**
     * @var string|null null until the server is asked, empty for servers other than Friendica
     */
    private ?string $friendicaVersion = null;

    /**
     * @param int $connection
     * @param string $apiUri
     *
     * @throws Exception
     */
    public function __construct(int $connection)
    {
        /* @var FediverseConnection $connection */
        $connection = FediverseConnection::query()->find($connection);

        if (empty($connection)) {
            throw new Exception('Connection not found');
        }

        $this->connection = $connection;
    }

    /**
     * @inheritDoc
     * @throws Exception
     */
    public function post(
        array $textData = [],
        array $media = [],
        mixed $reply = null,
        mixed $root = null,
        mixed $quote = null
    ): mixed {
        $deadline = time() + static::VIDEO_TIME_LIMIT;
        $videoIds = [];
        $tags = [];
        $refused = [];
        foreach (array_filter($media, static::isVideo(...)) as $key => $item) {
            if ($id = $this->uploadVideo($item, $deadline)) {
                $videoIds[$key] = $id;
            } elseif ($address = $this->getVideoAddress($item)) {
                $tags[] = '[video]' . $address . '[/video]';
            } else {
                $refused[] = $key;
            }
        }
        [$textData, $media] = $this->linkVideos($textData, $media, $refused);

        $data = $this->getStatus($textData, $tags);

        if (!empty($this->connection->cat)) {
            $data['friendica'] = ['category' => $this->connection->cat];
        }

        $mediaIds = [];
        foreach ($media as $key => $item) {
            if (static::isVideo($item)) {
                if (isset($videoIds[$key])) {
                    $mediaIds[] = $videoIds[$key];
                }

                continue;
            }

            for ($i = 0; $i <= 4; $i++) {
                try {
                    $result = $this->request('v2/media', ['description' => $item['text'] ?? ''], $item['path']);
                    Log::info('Image uploaded: ' . json_encode($result, JSON_UNESCAPED_UNICODE));

                    if (empty($result->id)) {
                        throw new Exception('No media id');
                    }

                    $mediaIds[] = $result->id;
                    break;
                } catch (Exception $e) {
                    if ($i == 4) {
                        continue;
                    }

                    Log::error('Image upload problem: ' . $e->getMessage());
                    sleep($i * $i);
                }
            }
        }

        if (!empty($mediaIds)) {
            $data['media_ids'] = $mediaIds;
        }

        if (!empty($reply)) {
            $data['in_reply_to_id'] = $reply;
        }

        if (!empty($quote)) {
            $data['quote_id'] = $quote;
        }


        $result = $this->postStatus($data, !empty($videoIds));

        // The server took the files but not the post: Mastodon, for example, has no posts with a video and images.
        if (!empty($videoIds) && !empty($result->error) && empty($result->id)) {
            Log::error('Post with a video refused: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
            [$textData, $media] = $this->linkVideos($textData, $media, array_keys($videoIds));
            $data = array_merge($data, $this->getStatus($textData, $tags));
            $data['media_ids'] = array_values(array_diff($mediaIds, $videoIds));
            $result = $this->postStatus(array_filter($data));
        }

        if (!empty($result->id)) {
            /** @var Post $post */
            $post = Post::query()->updateOrCreate([
                'connection' => 'fediverse',
                'connection_id' => $this->connection->id,
                'post_id' => $result->id,
                'parent_post_id' => $reply ?? $result->id,
                'root_post_id' => $root ?? $result->id,
            ]);
            static::createPostForward($post->id, $textData['post_id'], static::getPostIds($textData, $media));
        }

        return $result;
    }

    /**
     * @param array $data
     * @param bool $isPatient whether to try again when the server is busy: its videos are already there
     *
     * @return mixed
     */
    private function postStatus(array $data, bool $isPatient = false): mixed
    {
        // A server that knows this header makes one post of all the tries.
        $request = Http::withToken($this->connection->token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()]);
        for ($try = 1; ; $try++) {
            $response = $request->post($this->connection->url . 'api/v1/statuses', $data);
            // Only these two say that there is no post yet.
            if (!$isPatient || $try > 2 || !in_array($response->status(), [429, 503])) {
                return $response->object();
            }

            Log::warning('Post with a video: HTTP ' . $response->status() . ', trying again');
            Sleep::for($try * 5)->seconds();
        }
    }

    /**
     * @param array $textData
     * @param array $tags [video] tags
     *
     * @return array
     */
    private function getStatus(array $textData, array $tags): array
    {
        $data = [];
        if (!empty($textData['text'])) {
            $data['status'] = $textData['text'];
            $data['language'] = $textData['language'] ?? static::detectLanguage($textData['text']);
        }

        if (!empty($tags)) {
            $data['status'] = trim(($data['status'] ?? '') . "\n\n" . implode("\n", $tags));
        }

        return $data;
    }

    /**
     * @param array $item
     * @param int $deadline
     *
     * @return string|null the id to post the video with, null when the server doesn't take it
     */
    private function uploadVideo(array $item, int $deadline): ?string
    {
        if (empty($item['path'])) {
            return null;
        }

        $version = $this->getFriendicaVersion();
        if (
            $version
            && version_compare($version, static::FRIENDICA_WITH_VIDEO_UPLOAD, '<')
            && $item['mime'] !== 'image/gif' // a photo for Friendica
        ) {
            return null;
        }

        try {
            // A stream, so the file isn't held in memory.
            $response = Http::withToken($this->connection->token)
                ->timeout(max($deadline - time(), 1))
                ->attach('file', Utils::tryFopen($item['path'], 'rb'), File::basename($item['path']), ['Content-Type' => $item['mime']])
                ->post($this->connection->url . 'api/v2/media', ['description' => $item['text'] ?? '']);
            $id = $response->object()->id ?? null;

            // 202: uploaded, still to be processed; then 206 until it is done. The rest: the server is busy.
            while (!empty($id) && in_array($response->status(), [202, 206, 429, 502, 503, 504]) && time() < $deadline) {
                Sleep::for(2)->seconds();
                try {
                    $response = Http::withToken($this->connection->token)
                        ->timeout(10)
                        ->get($this->connection->url . 'api/v1/media/' . $id);
                } catch (Exception $e) {
                    Log::warning('Video status unknown: ' . $e->getMessage());
                }
            }

            if (empty($id) || $response->status() != 200) {
                throw new Exception('HTTP ' . $response->status() . ' ' . Str::limit($response->body(), 300));
            }
        } catch (Exception $e) {
            Log::error('Video upload problem: ' . $e->getMessage());

            return null;
        }

        Log::info('Video uploaded: ' . $id);

        return $id;
    }

    /**
     * @param array $item
     *
     * @return string|null an address Friendica can show the video from, null for other servers
     */
    private function getVideoAddress(array $item): ?string
    {
        return !empty($item['path']) && $this->getFriendicaVersion() ? TelegramVideo::publish($item) : null;
    }

    /**
     * @return string|null like "2024.03", null for servers other than Friendica
     */
    private function getFriendicaVersion(): ?string
    {
        if ($this->friendicaVersion === null) {
            try {
                $version = Http::timeout(10)->retry(3, 1000)->get($this->connection->url . 'api/v1/instance')->json('version');
                $this->friendicaVersion = preg_match('/Friendica\D*(\d{4}\.\d{2})/i', (string) $version, $match) ? $match[1] : '';
            } catch (Exception $e) {
                Log::error('Server version unknown: ' . $e->getMessage());
                $this->friendicaVersion = '';
            }
        }

        return $this->friendicaVersion ?: null;
    }

    /**
     * @throws Exception
     */
    private function request(string $request, array $args = [], ?string $file = null): mixed
    {
        $url = $this->connection->url . 'api/' . $request;
        $request = Http::withToken($this->connection->token);

        if (!empty($file)) {
            $request = $request->attach('file', File::get($file), File::basename($file));
        }

        return $request->post($url, $args)->object();
    }
}
