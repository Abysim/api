<?php

namespace App\Jobs;

use App\Helpers\FileHelper;
use App\Helpers\TelegramVideo;
use App\Mcp\Secrets;
use App\Models\Forward;
use App\Models\Post;
use App\MyCloudflareAI;
use App\Social;
use DeepL\Translator;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Longman\TelegramBot\Entities\Message;
use Longman\TelegramBot\Exception\TelegramException;
use Longman\TelegramBot\Request;
use Longman\TelegramBot\Telegram;
use OpenAI\Laravel\Facades\OpenAI;

class ProcessTelegramChannelPost implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @var Message
     */
    protected Message $channelPost;

    /**
     * @var Collection
     */
    protected Collection $forwards;

    /**
     * Loading a video takes up to 110 s, the wait for an album with one up to 80 s, then come the images' descriptions.
     * Below the queue's retry_after (300).
     *
     * @var int
     */
    public int $timeout = 280;


    /**
     * Create a new job instance.
     * @throws TelegramException
     */
    public function __construct(Message $channelPost, Collection $forwards)
    {
        $this->channelPost = $channelPost;
        $this->forwards = $forwards;
    }

    /**
     * Execute the job.
     * @throws TelegramException
     */
    public function handle(): void
    {
        $channelPost = $this->channelPost;

        $forwardedChat = $channelPost->getForwardFromChat();
        if ($forwardedChat && $forwardedChat->getId() != $channelPost->getChat()->getId()) {
            return;
        }

        $messageId = $channelPost->getMessageId();
        $replyToPost = $channelPost->getReplyToMessage();
        if ($replyToPost) {
            $replyToPostId = $replyToPost->getMessageId();
        }

        $media = [];

        try {
            $isGroupHead = false;
            $mediaGroupId = $channelPost->getMediaGroupId();
            $isVideo = TelegramVideo::find($channelPost) !== null;
            Log::info($messageId . ': job handling');
            if (!empty($mediaGroupId)) {
                // What the head needs if the file never comes: the caption, which may be the whole album's, and that it
                // is a video, for which it waits longer.
                $slot = ['text' => $channelPost->getCaption()] + ($isVideo ? TelegramVideo::describe($channelPost) : []);
                $mediaGroup = $this->updateMediaGroup(
                    $mediaGroupId,
                    static fn (array $group) => array_replace($group, [$messageId => $slot + ['isHead' => empty($group)]])
                );
                $isGroupHead = $mediaGroup[$messageId]['isHead'];
            }

            switch ($isVideo ? 'video' : $channelPost->getType()) {
                case 'photo':
                    $telegram = new Telegram(config('telegram.bot.api_token'), config('telegram.bot.username'));
                    $telegram->setDownloadPath(storage_path('app/public/telegram'));
                    $text = $channelPost->getCaption();
                    $photos = $channelPost->getPhoto();
                    $maxSize = 0;
                    foreach ($photos as $p) {
                        if ($p->getFileSize() > $maxSize) {
                            $maxSize = $p->getFileSize();
                            $photo = $p;
                        }
                    }

                    if (empty($photo)) {
                        throw new TelegramException('Photo not found');
                    }

                    for ($i = 0; $i <= 4; $i++) {
                        try {
                            $file = Request::getFile(['file_id' => $photo->getFileId()]);
                            if ($file->isOk()) {
                                if (Request::downloadFile($file->getResult())) {
                                    $media[$messageId] = [
                                        'url' => asset(Storage::url('telegram/' . $file->getResult()->getFilePath())),
                                        'path' => storage_path('app/public/telegram/' . $file->getResult()->getFilePath()),
                                    ];
                                    break;
                                }
                            }
                        } catch (Exception $e) {
                            Log::warning($messageId . ': photo not loaded, try ' . ($i + 1) . ': ' . Secrets::scrub($e->getMessage()));
                        }
                    }
                    if (empty($media)) {
                        $problem = 'File not found';
                    }

                    break;
                case 'video':
                    new Telegram(config('telegram.bot.api_token'), config('telegram.bot.username')); // for Request
                    $text = $channelPost->getCaption();
                    $media[$messageId] = TelegramVideo::load($channelPost);

                    break;
                case 'text':
                    $text = $channelPost->getText();
                    break;
                default:
                    $text = $channelPost->getCaption();
                    $problem = 'Unsupported type';
            }

            if (!empty($problem)) {
                if (empty($mediaGroupId)) {
                    throw new TelegramException($problem);
                }

                // The album's other files still go out, also when this job is their head.
                Log::error($messageId . ': ' . $problem);
                $media[$messageId] = ['path' => null];
            }

            if (!empty($mediaGroupId)) {
                $slot = ['text' => $text, 'isHead' => $isGroupHead] + $media[$messageId];
                $fill = static fn (array $group) => array_replace($group, [$messageId => $slot]);
                $mediaGroup = $this->updateMediaGroup($mediaGroupId, $fill);

                Log::info($messageId . ': ' . json_encode($mediaGroup[$messageId], JSON_UNESCAPED_UNICODE));

                $itemCount = 0;
                for ($i = 0; $i < ($isGroupHead && $this->hasVideo($mediaGroup) ? 10 : 4); $i++) {
                    Sleep::for($isGroupHead ? 8 : 1)->seconds();
                    $mediaGroup = Cache::get($mediaGroupId);
                    foreach ($mediaGroup as $id => $item) {
                        if (!array_key_exists('path', $item)) {
                            // Two writes at once: only if this host holds a process up for longer than the lock lives.
                            if ($id == $messageId) {
                                $this->updateMediaGroup($mediaGroupId, $fill);
                                Log::warning($messageId . ': media group collision. Fixing.');
                            }

                            continue 2;
                        }
                        if ($isGroupHead && $id != $messageId && $item['isHead']) {
                            if ($id < $messageId) {
                                $slot['isHead'] = false;
                                $this->updateMediaGroup(
                                    $mediaGroupId,
                                    static fn (array $group) => array_replace($group, [$messageId => $slot])
                                );
                                Log::warning($messageId . ': media group collision. Resolving.');

                                return;
                            } else {
                                Log::warning($messageId . ': media group collision. Waiting.');

                                continue 2;
                            }
                        }
                    }

                    // Videos hold the workers for longer, so the jobs of an album's last items may still be queued when
                    // all the items that have come are loaded: go on until two looks in a row find no new item.
                    $isWaiting = $isGroupHead && $this->hasVideo($mediaGroup);
                    if ($i > ($isWaiting ? 1 : 0) && (!$isWaiting || count($mediaGroup) == $itemCount)) {
                        break;
                    }
                    $itemCount = count($mediaGroup);
                }

                if ($isGroupHead) {
                    $text = '';
                    ksort($mediaGroup);
                    $first = true;
                    foreach ($mediaGroup as $id => $item) {
                        if (empty($text) && !empty($item['text'])) {
                            $text = $item['text'];

                            if ($first) {
                                $mediaGroup[$id]['text'] = '';
                            }

                            break;
                        }

                        $first = false;
                    }

                    $media = $this->dropUnloaded($mediaGroup);
                    if (empty($media)) {
                        throw new TelegramException('No file of the album can be posted');
                    }
                } else {
                    return;
                }
            }

            $language = Social::detectLanguage($text);

            foreach ($media as &$item) {
                // A video is described by the picture that stands for it.
                $image = ($item['type'] ?? null) === 'video' ? $item['preview'] ?? null : $item['path'];
                if (empty($item['text'])) {
                    $item['text'] = $image ? FileHelper::generateImageCaption($image, $language) : '';
                }
            }

            Log::info($messageId . ': ' . $text);

            $reply = null;
            $quote = null;
            if (!empty($replyToPostId)) {
                /** @var Post $replyPost */
                $replyPost = Post::query()->where([
                    'connection' => 'telegram',
                    'connection_id' => $channelPost->getChat()->getId(),
                    'post_id' => $replyToPostId,
                ])->first();

                if (!empty($replyPost)) {
                    /** @var Post $lastPost */
                    $lastPost = Post::query()->where([
                        'connection' => 'telegram',
                        'connection_id' => $channelPost->getChat()->getId(),
                    ])->orderByRaw('CAST(post_id AS UNSIGNED) DESC')->first();

                    if ($lastPost->root_post_id == $replyPost->root_post_id) {
                        $reply = $replyPost;
                    } else {
                        $quote = $replyPost;
                    }
                }
            }

            foreach ($this->forwards as $forward) {
                Log::info($messageId . ': ' . json_encode($forward->getAttributes()));

                PostToSocial::dispatch(
                    $messageId,
                    $forward,
                    ['text' => $text ?? '', 'language' => $language],
                    $media,
                    $reply,
                    $quote,
                );
            }
        } catch (Exception $e) {
            Log::error($messageId . ': ' . Secrets::scrub($e->getMessage()));
        }
    }

    /**
     * Changes the album in the cache in one step, so that two items that come at once don't overwrite each other. It is
     * kept for longer than its head waits for the rest: 32 s, with a video 80 s.
     */
    private function updateMediaGroup(string $mediaGroupId, callable $change): array
    {
        return Cache::lock($mediaGroupId . ':lock', 5)->block(10, function () use ($mediaGroupId, $change) {
            $mediaGroup = $change(Cache::get($mediaGroupId) ?? []);
            Cache::put($mediaGroupId, $mediaGroup, $this->hasVideo($mediaGroup) ? 180 : 60);

            return $mediaGroup;
        });
    }

    private function hasVideo(array $mediaGroup): bool
    {
        return in_array('video', array_column($mediaGroup, 'type'));
    }

    /**
     * The album without the items whose files have not come, so the others still go out. A video stays: at least its link
     * can be posted.
     */
    private function dropUnloaded(array $mediaGroup): array
    {
        foreach ($mediaGroup as $id => $item) {
            if (!array_key_exists('path', $item)) {
                Log::warning($id . ': not loaded in time, the album goes out without this file');
            }
            if (empty($item['path']) && ($item['type'] ?? null) !== 'video') {
                unset($mediaGroup[$id]);
            }
        }

        return $mediaGroup;
    }
}
