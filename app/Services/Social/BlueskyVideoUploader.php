<?php

namespace App\Services\Social;

use App\Bluesky;
use Exception;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Uploads videos through Bluesky's video service, which prepares them before the post is made: a post whose video the
 * service refuses would stay without one. https://bsky.network/docs/about-bluesky-content/video
 *
 * The service keeps the finished file on the account's own server (PDS), so it works with a token for that server.
 */
class BlueskyVideoUploader
{
    private const SERVICE = 'https://video.bsky.app/xrpc/';

    /** The formats the service takes. It makes an mp4 of each. */
    private const MIME_TYPES = ['video/mp4', 'video/mpeg', 'video/webm', 'video/quicktime', 'image/gif'];

    /** Seconds for all the videos of a post together: the posts must be out before the queue's retry_after (300). */
    private const TIME_LIMIT = 200;

    private const POLL_PAUSE = 2;

    private const UPLOAD_TRIES = 2;

    private const UPLOAD_TIMEOUT = 100;

    private const STATUS_TIMEOUT = 5;

    public function __construct(private readonly Bluesky $bluesky, private readonly string $did)
    {
    }

    /**
     * @param array $videos media items with a `path`
     *
     * @return array the blobs to put into posts, under the videos' keys. The log says why one is missing.
     */
    public function upload(array $videos): array
    {
        if (empty($videos)) {
            return [];
        }

        $deadline = time() + self::TIME_LIMIT;
        // Throwable here and below: an answer of an unexpected shape must cost the video, not the whole post.
        try {
            $token = $this->getToken();
        } catch (Throwable $e) {
            Log::error('Bluesky video: no upload token: ' . $e->getMessage());

            return [];
        }

        // All of them first, then the waiting: the service works on them at the same time.
        $blobs = [];
        $jobs = [];
        foreach ($videos as $key => $video) {
            try {
                $job = $this->start($video, $token, $deadline);
                if (!empty($job->blob)) {
                    $blobs[$key] = $job->blob;
                } else {
                    $jobs[$key] = $job->jobId;
                }
            } catch (Throwable $e) {
                Log::error('Bluesky video: ' . basename($video['path']) . ' refused: ' . $e->getMessage());
            }
        }

        return $blobs + $this->wait($jobs, $deadline);
    }

    /**
     * @throws Exception
     */
    private function getToken(): string
    {
        $repo = $this->bluesky->request('GET', 'com.atproto.repo.describeRepo', ['repo' => $this->did]);
        foreach ($repo->didDoc->service ?? [] as $service) {
            if (str_ends_with($service->id ?? '', '#atproto_pds')) {
                $server = rtrim($service->serviceEndpoint, '/');
            }
        }
        if (empty($server) || !str_starts_with($server, 'https://')) {
            throw new Exception('the account\'s server is unknown: ' . Str::limit(json_encode($repo), 300));
        }

        $response = $this->bluesky->request('GET', $server . '/xrpc/com.atproto.server.getServiceAuth', [
            'aud' => 'did:web:' . parse_url($server, PHP_URL_HOST),
            'lxm' => 'com.atproto.repo.uploadBlob',
            'exp' => time() + 1800,
        ]);
        if (empty($response->token)) {
            throw new Exception(Str::limit(json_encode($response), 300));
        }

        return $response->token;
    }

    /**
     * @return object the service's job, already with a `blob` or still with its `jobId` only
     * @throws Exception
     */
    private function start(array $video, string $token, int $deadline): object
    {
        if (!in_array($video['mime'], self::MIME_TYPES)) {
            throw new Exception('unsupported format ' . $video['mime']);
        }

        $url = self::SERVICE . 'app.bsky.video.uploadVideo?' . http_build_query([
            'did' => $this->did,
            'name' => basename($video['path']),
        ]);

        for ($i = 1; ; $i++) {
            $seconds = min($deadline - time(), self::UPLOAD_TIMEOUT);
            if ($seconds <= 0) {
                throw new Exception('no time left');
            }

            try {
                // A stream, so the file isn't held in memory.
                $response = Http::withToken($token)
                    ->timeout($seconds)
                    ->withBody(Utils::streamFor(Utils::tryFopen($video['path'], 'rb')), $video['mime'])
                    ->post($url);
            } catch (Exception $e) {
                if ($i < self::UPLOAD_TRIES) {
                    Log::warning('Bluesky video: upload failed, trying again: ' . $e->getMessage());
                    continue;
                }

                throw $e;
            }

            $data = $response->object();
            $job = $data->jobStatus ?? $data;
            // A video sent before is answered with an error (already_exists), but with its job too.
            if (!empty($job->jobId) || !empty($job->blob)) {
                Log::info('Bluesky video: ' . json_encode($job));

                return $job;
            }

            if ($i >= self::UPLOAD_TRIES || !$response->serverError()) {
                throw new Exception('HTTP ' . $response->status() . ' ' . Str::limit($response->body(), 300));
            }

            Sleep::for(self::POLL_PAUSE)->seconds();
        }
    }

    private function wait(array $jobs, int $deadline): array
    {
        $blobs = [];
        $answer = '';
        for ($i = 0; $i < self::TIME_LIMIT / self::POLL_PAUSE && $jobs; $i++) {
            foreach ($jobs as $key => $id) {
                // One look at each in any case: the service may be done while the uploads took all the time.
                if ($i > 0 && time() >= $deadline) {
                    break 2;
                }

                try {
                    $response = Http::timeout(self::STATUS_TIMEOUT)->get(self::SERVICE . 'app.bsky.video.getJobStatus', ['jobId' => $id]);
                } catch (Throwable $e) { // not only a ConnectionException: a connection reset half-way is another one
                    Log::warning('Bluesky video: no job status: ' . $e->getMessage());
                    continue;
                }

                $answer = 'HTTP ' . $response->status() . ' ' . Str::limit($response->body(), 300);
                $job = $response->object()->jobStatus ?? null;
                if (!empty($job->blob)) {
                    $blobs[$key] = $job->blob;
                    unset($jobs[$key]);
                } elseif (in_array($job->state ?? null, ['JOB_STATE_COMPLETED', 'JOB_STATE_FAILED'])) {
                    Log::error('Bluesky video: not processed: ' . json_encode($job));
                    unset($jobs[$key]);
                }
            }

            if ($jobs) {
                Sleep::for(self::POLL_PAUSE)->seconds();
            }
        }

        foreach ($jobs as $id) {
            Log::error('Bluesky video: job ' . $id . ' not finished in time, last answer: ' . $answer);
        }

        return $blobs;
    }
}
