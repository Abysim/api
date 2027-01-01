<?php

namespace App\Jobs;

use App\Helpers\FileHelper;
use App\Helpers\TelegramAlbum;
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

    /** Looks at an album in one round of its head's wait, and the seconds before each. */
    private const LOOKS = 4;

    private const LOOK_PAUSE = 8;

    /**
     * Rounds after which an album goes out without the files that are still missing. From the second round on the jobs of
     * all its items have started, and the last of them may need 110 s for a video.
     */
    private const MAX_ROUNDS = 5;

    /**
     * @var Message
     */
    protected Message $channelPost;

    /**
     * @var Collection
     */
    protected Collection $forwards;

    /**
     * Which round of waiting for its album this job is, when it's the album's head
     *
     * @var int
     */
    protected int $round = 1;

    /**
     * Loading a video takes up to 110 s, a round of waiting for an album 32 s, then come the images' descriptions.
     * Below the queue's retry_after (300).
     *
     * @var int
     */
    public int $timeout = 280;


    /**
     * Create a new job instance.
     * @throws TelegramException
     */
    public function __construct(Message $channelPost, Collection $forwards, int $round = 1)
    {
        $this->channelPost = $channelPost;
        $this->forwards = $forwards;
        $this->round = $round;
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
            Log::info($messageId . ': job handling');
            $album = TelegramAlbum::of($channelPost);
            $album?->add();

            if ($this->round == 1) {
                $text = $channelPost->getType() === 'text' ? $channelPost->getText() : $channelPost->getCaption();
                $media = $this->loadMedia($album !== null);

                if ($album && !$album->fill($media[$messageId])) {
                    // Like an item on its own: a video without a file still has its link.
                    if (empty($media[$messageId]['path']) && ($media[$messageId]['type'] ?? null) !== 'video') {
                        return;
                    }

                    Log::warning($messageId . ': the album is already out without this item, it goes out on its own');
                    $replyToPostId = $album->getHead();
                    $album = null;
                }
            }

            if ($album) {
                if (!$album->isHead()) {
                    return;
                }

                if (!$this->waitFor($album) && $this->round < self::MAX_ROUNDS) {
                    // To the end of the queue, behind the jobs of the album's other items: they may need this worker.
                    Log::info($messageId . ': the album still waits for files, round ' . $this->round);
                    static::dispatch($channelPost, $this->forwards, $this->round + 1);

                    return;
                }

                [$text, $media] = $album->take();
                if (empty($media)) {
                    throw new TelegramException('No file of the album can be posted');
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
     * Loads the post's file.
     *
     * @return array the media item under the post's id, nothing for a text. An album's item without a file has a null
     *     `path`: the album's other files still go out, also when this job is their head.
     * @throws TelegramException when a post of its own has no file to send
     */
    private function loadMedia(bool $isInAlbum): array
    {
        $messageId = $this->channelPost->getMessageId();
        $type = $this->channelPost->getType();
        if ($type === 'text') {
            return [];
        }

        $telegram = new Telegram(config('telegram.bot.api_token'), config('telegram.bot.username')); // for Request
        if (TelegramVideo::find($this->channelPost)) {
            $item = TelegramVideo::load($this->channelPost);
        } elseif ($type === 'photo') {
            $telegram->setDownloadPath(storage_path('app/public/telegram'));
            $item = $this->loadPhoto();
            $problem = 'File not found';
        } else {
            $problem = 'Unsupported type';
        }

        if (empty($item)) {
            if (!$isInAlbum) {
                throw new TelegramException($problem);
            }

            Log::error($messageId . ': ' . $problem);
            $item = ['path' => null];
        }

        Log::info($messageId . ': ' . json_encode($item, JSON_UNESCAPED_UNICODE));

        return [$messageId => $item];
    }

    /**
     * @return array|null the largest size of the photo
     */
    private function loadPhoto(): ?array
    {
        $maxSize = 0;
        foreach ($this->channelPost->getPhoto() as $size) {
            if ($size->getFileSize() > $maxSize) {
                $maxSize = $size->getFileSize();
                $photo = $size;
            }
        }

        if (empty($photo)) {
            return null;
        }

        for ($i = 0; $i <= 4; $i++) {
            try {
                $file = Request::getFile(['file_id' => $photo->getFileId()]);
                if ($file->isOk() && Request::downloadFile($file->getResult())) {
                    return [
                        'url' => asset(Storage::url('telegram/' . $file->getResult()->getFilePath())),
                        'path' => storage_path('app/public/telegram/' . $file->getResult()->getFilePath()),
                    ];
                }
            } catch (Exception $e) {
                Log::warning($this->channelPost->getMessageId() . ': photo not loaded, try ' . ($i + 1) . ': ' . Secrets::scrub($e->getMessage()));
            }
        }

        return null;
    }

    /**
     * @return bool whether all the files of the album have come in this round
     */
    private function waitFor(TelegramAlbum $album): bool
    {
        for ($look = 1; $look <= self::LOOKS; $look++) {
            Sleep::for(self::LOOK_PAUSE)->seconds();

            // Two looks at least: the update of an album's last item may come only with the bot's next poll.
            if ($album->isLoaded() && ($look > 1 || $this->round > 1)) {
                return true;
            }
        }

        return false;
    }
}
