<?php

namespace App\Http\Controllers;

use App\Bluesky;
use App\Enums\FlickrPhotoStatus;
use App\Mcp\Secrets;
use App\Models\BlueskyConnection;
use App\Models\ExcludedTag;
use App\Models\FlickrPhoto;
use App\MyCloudflareAI;
use App\Services\BigCatsService;
use DeepL\Translator;
use Exception;
use GuzzleHttp\Exception\ServerException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Laravel\Facades\Image;
use Jenssegers\ImageHash\ImageHash;
use Jenssegers\ImageHash\Implementations\PerceptualHash;
use JeroenG\Flickr\FlickrLaravelFacade;
use JeroenG\Flickr\Response as FlickrResponse;
use Longman\TelegramBot\Entities\InlineKeyboard;
use Longman\TelegramBot\Entities\Message;
use Longman\TelegramBot\Request;
use RuntimeException;
use Throwable;

/**
 * Class FlickrPhotoController
 * @package App\Http\Controllers
 */
class FlickrPhotoController extends Controller
{
    private const TEXT_TAGS_COUNT = 12;
    private const TITLE_TRIM_CHARS = ".\n\r\t\v\0";

    public const TAGS = [
        'lion' => '#лев',
        'tiger' => '#тигр',
        'panther' => '#пантера',
        'leopard' => '#леопард',
        'jaguar' => '#ягуар',
        'cheetah' => '#гепард',
        'ocelot' => '#оцелот',
        'lynx' => '#рись',
        'puma' => '#пума',
        'cougar' => '#пума',
        'caracal' => '#каракал',
        'serval' => '#сервал',
        'lioness' => '#лев',
        'whitelion' => '#лев #білийлев',
        'tigress' => '#тигр',
        'whitetiger' => '#тигр #білийтигр',
        'snowleopard' => '#ірбіс',
        'blackleopard' => '#леопард #пантера',
        'leopardess' => '#леопард',
        'blackjaguar' => '#ягуар #пантера',

        'snep' => '#ірбіс',
        'schneeleopard' => '#ірбіс',
        'irbis' => '#ірбіс',
        'blackpanther' => '#пантера',
        'lions' => '#лев',
        'lionesses' => '#лев',
        'whitelions' => '#лев #білийлев',
        'tigers' => '#тигр',
        'tigresses' => '#тигр',
        'whitetigers' => '#тигр #білийтигр',
        'panthers' => '#пантера',
        'snowleopards' => '#ірбіс',
        'blackleopards' => '#леопард #пантера',
        'leopards' => '#леопард',
        'leopardesses' => '#леопард',
        'jaguars' => '#ягуар',
        'blackjaguars' => '#ягуар #пантера',
        'cheetahs' => '#гепард',
        'ocelots' => '#оцелот',
        'lynxes' => '#рись',

        'pumas' => '#пума',
        'cougars' => '#пума',
        'caracals' => '#каракал',
        'servals' => '#сервал',
        'sneps' => '#ірбіс',
        'irbises' => '#ірбіс',
        'blackpanthers' => '#пантера',
        'mountainlion' => '#пума',
        'mountainlions' => '#пума',
        'leopardcub' => '#леопард',
        'bigcats' => '',
        'bigcat' => '',
        'lioncub' => '#лев',
        'tigercub' => '#тигр',
        'jaguarcub' => '#ягуар',
        'cheetahcub' => '#гепард',
        'lynxcub' => '#рись',
        'kingcheetah' => '#гепард #королівськийгепард',
        'pumacub' => '#пума',
        'cloudedleopard' => '#димчастапантера',

        'maleleopardathide' => '#леопард',
        'kingcheetahs' => '#гепард #королівськийгепард',
        'lioncubs' => '#лев',
        'tigercubs' => '#тигр',
        'jaguarcubs' => '#ягуар',
        'cheetahcubs' => '#гепард',
        'lynxcubs' => '#рись',
        'cloudedleopards' => '#димчастапантера',
        'malelion' => '#лев',
        'maletiger' => '#тигр',
        'malepanther' => '#пантера',
        'maleleopard' => '#леопард',
        'malejaguar' => '#ягуар',
        'malecheetah' => '#гепард',
        'femalelion' => '#лев',
        'femaletiger' => '#тигр',
        'femalepanther' => '#пантера',
        'femaleleopard' => '#леопард',
        'femalejaguar' => '#ягуар',
        'femalecheetah' => '#гепард',
    ];

    private const LICENSES = [
        1 => 'Attribution-NonCommercial-ShareAlike License',
        2 => 'Attribution-NonCommercial License',
        3 => 'Attribution-NonCommercial-NoDerivs License',
        4 => 'CC BY 2.0',
        5 => 'Attribution-ShareAlike License',
        6 => 'Attribution-NoDerivs License',
        7 => 'No known copyright restrictions',
        9 => 'Public Domain Dedication (CC0)',
        10 => 'Public Domain Mark',
        11 => 'CC BY 4.0',
        12 => 'CC BY-SA 4.0',
        13 => 'CC BY-ND 4.0',
        14 => 'CC BY-NC 4.0',
        15 => 'CC BY-NC-SA 4.0',
        16 => 'CC BY-NC-ND 4.0',
    ];

    private const LOAD_TIME = '16:00:00';

    public const DAILY_PUBLISH_COUNT_LIMIT = 4;

    /** Largest sizes tried for one photo, so that a failure doesn't end in publishing a thumbnail. */
    private const FILE_ATTEMPTS = 3;

    /** Runs without a file after which a new photo is given up; only runs that got the files of most photos count. */
    private const FILE_FAILURES_LIMIT = 48;

    /** Flickr error codes about the photo itself: 1 deleted, 2 private. All others are about the API or the key. */
    private const GONE_CODES = [1, 2];

    /** The only addresses photo files are downloaded from; the last part becomes the name of a public file. */
    private const FILE_ADDRESS = '~^https://([a-z0-9-]+\.)+staticflickr\.com/([\w-]+/)*[\w-]+\.(jpe?g|png|gif)$~iD';

    /**
     * @var string[];
     */
    private array $excludedTags = [];
    private ?ImageHash $imageHasher = null;

    /** Photos whose file was loaded from Flickr in this run. */
    private int $loadedFilesCount = 0;

    /** @var FlickrPhoto[] photos left without a file in this run */
    private array $photosWithoutFile = [];

    /**
     * @return string[]
     */
    private function getExcludedTags(): array
    {
        if (empty($this->excludedTags)) {
            $this->excludedTags = ExcludedTag::query()->pluck('name')->all();
        }

        return $this->excludedTags;
    }

    /**
     * Publishes the next photo if it is time for one. The scheduler runs it as its own command (flickr-photo:publish),
     * so that a news loading that is longer than an hour doesn't skip the next hour's photo.
     *
     * @return void
     */
    public function publishNext(): void
    {
        try {
            $this->publish();
        } catch (Throwable $e) {
            Log::error('Flickr photo publishing error: ' . $this->errorText($e));
        }
    }

    /**
     * @param bool $publish whether to publish a photo first
     *
     * @return void
     */
    public function process(bool $publish = true): void
    {
        Log::info('Processing Flickr photos');
        $this->loadedFilesCount = 0;
        $this->photosWithoutFile = [];

        if ($publish) {
            $this->publishNext();
        }

        try {
            $newsController = app(NewsController::class);
            $newsController->process();
        } catch (Exception $e) {
            Log::error('News processing error: ' . $e->getMessage());
        }

        $models = [];
        if (now()->format('H:i:s') >= self::LOAD_TIME) {
            $queueSize = FlickrPhoto::query()->whereIn('status', [
                FlickrPhotoStatus::APPROVED,
                FlickrPhotoStatus::PENDING_REVIEW,
            ])->distinct('owner', 'publish_tags')->count();
            Log::info('Queue size: ' . $queueSize);

            try {
                $models = $this->loadPhotos($queueSize <= self::DAILY_PUBLISH_COUNT_LIMIT);
            } catch (Throwable $e) {
                Log::error('Flickr photo search error: ' . $this->errorText($e));
            }
        }

        foreach (FlickrPhoto::query()->whereIn('status', [
            FlickrPhotoStatus::CREATED,
            FlickrPhotoStatus::PENDING_REVIEW,
        ])->whereNotIn('id', array_keys($models))->get() as $model) {
            $models[$model->id] = $model;
        }

        $this->processPhotos($models);
        $this->countFileFailures();

        $this->deletePhotoFiles();
    }

    /**
     * @return void
     */
    private function deletePhotoFiles(): void
    {
        /** @var FlickrPhoto[] $models */
        $models = FlickrPhoto::query()
            ->where('status', FlickrPhotoStatus::PUBLISHED)
            ->whereNotNull('filename')
            ->where('published_at', '<', now()->subDay()->toDateTimeString())
            ->get();

        foreach ($models as $model) {
            $model->deleteFile();

            if ($model->message_id) {
                Request::editMessageCaption([
                    'chat_id' => explode(',', config('telegram.admins'))[0],
                    'message_id' => $model->message_id,
                    'caption' => '',
                ]);

                $response = Request::deleteMessage([
                    'chat_id' => explode(',', config('telegram.admins'))[0],
                    'message_id' => $model->message_id,
                ]);
                if ($response->isOk()) {
                    $model->message_id = null;
                    $model->save();
                }
            }
        }

        $models = FlickrPhoto::query()
            ->whereIn('status', [
                FlickrPhotoStatus::REJECTED_BY_TAG,
                FlickrPhotoStatus::REJECTED_MANUALLY,
                FlickrPhotoStatus::REJECTED_BY_DUPLICATION,
            ])
            ->whereNotNull('filename')
            ->get();

        foreach ($models as $model) {
            $model->deleteFile();
        }
    }

    /**
     * @return int
     */
    private function getDailyPublishCount(): int
    {
        $pendingPublishSize = FlickrPhoto::query()->where('status', FlickrPhotoStatus::APPROVED)->count();
        $publishedLastMonth = FlickrPhoto::query()
            ->where('status', FlickrPhotoStatus::PUBLISHED)
            ->where('published_at', '>', now()->subDays(30)->toDateTimeString())
            ->count();
        $targetPublishRate = self::DAILY_PUBLISH_COUNT_LIMIT *  30 * 30 / max($publishedLastMonth, 1);

        $dailyPublishCount = $pendingPublishSize  > self::DAILY_PUBLISH_COUNT_LIMIT * $targetPublishRate ? (int) ceil(
            24 / max(floor(24 / ceil($pendingPublishSize / $targetPublishRate)), 3)
        ) : min(max($pendingPublishSize - 1, 1), self::DAILY_PUBLISH_COUNT_LIMIT);

        Log::info(sprintf(
            'Pending publish: %d; last month: %d; target rate: %0.2f; daily rate: %0.2f; daily count: %d',
            $pendingPublishSize,
            $publishedLastMonth,
            $targetPublishRate,
            $pendingPublishSize / $targetPublishRate,
            $dailyPublishCount
        ));

        return $dailyPublishCount;
    }

    /**
     * @param int[] $skipIds photos that turned out to be unpublishable in this run
     *
     * @return void
     */
    private function publish(array $skipIds = []): void
    {
        $dailyPublishCount = $this->getDailyPublishCount();
        $now = now()->format('m-d H:i');
        if (($now > '12-31 09:30' && $now <= '12-31 23:59') || ($now >= '01-01 00:00' && $now < '01-01 12:30')) {
            $dailyPublishCount = 24;
            Log::info('Happy New Year!');
        }

        /** @var FlickrPhoto[] $lastPublishedPhotos */
        $lastPublishedPhotos = FlickrPhoto::where('status', FlickrPhotoStatus::PUBLISHED)
            ->latest('published_at')
            ->limit(max($dailyPublishCount - 1, 1))
            ->get()
            ->all();
        $publishInterval = intdiv(1440, $dailyPublishCount) - 30;

        if (
            empty($lastPublishedPhotos[0]->published_at)
            || now()->subMinutes($publishInterval)->gt($lastPublishedPhotos[0]->published_at)
        ) {
            Log::info('Publishing Flickr photos');
            /** @var FlickrPhoto[] $photosToPublish */
            $photosToPublish = FlickrPhoto::whereIn('status', [
                FlickrPhotoStatus::APPROVED,
                FlickrPhotoStatus::PENDING_REVIEW
            ])->whereNotIn('id', $skipIds)->get()->all();

            Log::info('Publish queue size: ' . count($photosToPublish));

            if (!empty($photosToPublish)) {
                $photoToPublish = array_shift($photosToPublish);
                foreach ($photosToPublish as $photo) {
                    $comparison = $photo->status->value <=> $photoToPublish->status->value
                        ?: $photo->publishScore($lastPublishedPhotos) <=> $photoToPublish->publishScore($lastPublishedPhotos)
                            ?: $photo->publishTagsScore() <=> $photoToPublish->publishTagsScore()
                                ?: $photo->classificationScore() <=> $photoToPublish->classificationScore()
                                    ?: $photoToPublish->posted_at <=> $photo->posted_at;

                    if ($comparison > 0) {
                        $photoToPublish = $photo;
                    }
                }

                $this->publishPhoto($photoToPublish, $skipIds);
            }
        }
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return string
     */
    private function loadPhotoLicense(FlickrPhoto $model): string
    {
        $result = '';
        try {
            $licenseResponse = $this->requestPhoto('flickr.photos.licenses.getLicenseHistory', [
                'photo_id' => $model->id,
            ]);

            $dateChange = 0;
            if ($licenseResponse) {
                Log::info($model->id . ': License history: ' . json_encode($licenseResponse->license_history));

                foreach ($licenseResponse->license_history as $license) {
                    if (empty($license['new_license'])) {
                        $result = $license['old_license'];

                        break;
                    } elseif ($license['date_change'] > $dateChange) {
                        $result = $license['new_license'];
                        $dateChange = $license['date_change'];
                    }
                }
            }
        } catch (ServerException $e) {
            $result = self::LICENSES[1];

            Log::error($model->id . ': License history error: ' . $this->errorText($e));
        }

        return $result;
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return string|null
     */
    private function checkPhotoFile(FlickrPhoto $model): ?string
    {
        $errorMessage = null;

        $model->source_url = null;
        $model->thumbnail_url = null;
        $model->thumbnail_width = null;
        $model->thumbnail_height = null;
        $this->loadPhotoFile($model);

        if (empty($model->filename)) {
            $errorMessage = 'Photo file missing!';
            $model->status = FlickrPhotoStatus::PENDING_REVIEW;
            $model->save();
        } elseif ($model->source_url && basename($model->source_url) !== $model->filename && $this->isPictureReplaced($model)) {
            $errorMessage = 'The author replaced the picture on Flickr, check the new one!';
        }

        return $errorMessage;
    }

    /**
     * Flickr no longer lists the stored file: a new name often holds the same picture, but it is also what a picture
     * replaced by its author looks like. The site and IFTTT show Flickr's current picture, so it is compared with the
     * reviewed one, and a different one goes to a new review message in place of the old file and message.
     */
    private function isPictureReplaced(FlickrPhoto $model): bool
    {
        $oldFile = $model->filename;
        $oldHash = $model->perceptual_hash ?? $this->perceptualHash($model);
        if (
            !$this->downloadPhoto($model, $this->fileSources($this->loadPhotoSizes($model)))
            && !$this->downloadPhoto($model, array_filter([$model->thumbnail_url]))
        ) {
            return false;
        }

        $newFile = $model->filename;
        if ($newFile === $oldFile) {
            return false;
        }
        $newHash = $this->perceptualHash($model);
        $distance = $oldHash === null || $newHash === null ? null : $this->hammingDistance($oldHash, $newHash);
        Log::info($model->id . ": Flickr lists $newFile instead of $oldFile, hash distance: " . ($distance ?? 'unknown'));
        if ($distance === null || $distance <= (int) config('services.flickr.hash_threshold', 10)) {
            Storage::delete('public/flickr/' . $newFile);
            $model->filename = $oldFile;

            return false;
        }

        Storage::delete('public/flickr/' . $oldFile);
        $oldMessage = ['chat_id' => explode(',', config('telegram.admins'))[0], 'message_id' => $model->message_id];
        $model->perceptual_hash = $newHash;
        $model->status = FlickrPhotoStatus::PENDING_REVIEW;
        // Without a message the photo goes to review again later in this run, or in the next one, if Telegram fails now.
        $model->message_id = null;
        $model->save();
        try {
            // Telegram doesn't delete old messages: then the buttons at least have to go from the old picture.
            if ($oldMessage['message_id'] && !Request::deleteMessage($oldMessage)->isOk()) {
                Request::editMessageReplyMarkup($oldMessage + ['reply_markup' => new InlineKeyboard([])]);
            }
            $this->sendPhotoToReview($model);
        } catch (Throwable $e) {
            Log::error($model->id . ': Replaced photo not sent to review yet: ' . $this->errorText($e));
        }

        return true;
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return string|null
     */
    private function checkLicense(FlickrPhoto $model): ?string
    {
        $errorMessage = null;

        $license = $this->loadPhotoLicense($model);
        if (!in_array($license, self::LICENSES) && !isset(self::LICENSES[$license])) {
            $errorMessage = 'The author removed the photo from the publication!';
            $model->status = FlickrPhotoStatus::REMOVED_BY_AUTHOR;
            $model->save();
        }

        return $errorMessage;
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return bool
     */
    private function isPublishingAllowed(FlickrPhoto $model): bool
    {
        $errorMessage = $this->checkPhotoFile($model);

        if (is_null($errorMessage)) {
            $errorMessage = $this->checkLicense($model);
        }

        if (!empty($errorMessage)) {
            Log::error($model->id . ': ' . $errorMessage);
            try {
                Request::editMessageReplyMarkup([
                    'chat_id' => explode(',', config('telegram.admins'))[0],
                    'message_id' => $model->message_id,
                    'reply_markup' => $model->getInlineKeyboard(),
                ]);
                Request::sendMessage([
                    'chat_id' => explode(',', config('telegram.admins'))[0],
                    'reply_to_message_id' => $model->message_id,
                    'text' => $errorMessage,
                    'reply_markup' => new InlineKeyboard([['text' => '❌Delete', 'callback_data' => 'delete']]),
                ]);
            } catch (Exception $e) {
                Log::error($model->id . ': Error sending error message: ' . $e->getMessage());
            }

            return false;
        }

        return true;
    }

    /**
     * @param FlickrPhoto $model
     * @param int[] $skipIds
     *
     * @return void
     */
    private function publishPhoto(FlickrPhoto $model, array $skipIds = []): void
    {
        if (!$this->isPublishingAllowed($model)) {
            $this->publish([...$skipIds, $model->id]);

            return;
        }

        if (empty($model->source_url) || empty($model->thumbnail_url)) {
            $this->loadPhotoFile($model);
        }

        if (!empty($model->thumbnail_url)) {
            try {
                $bigCatsService = new BigCatsService();
                if ($bigCatsService->publishPhoto($model) === false) {
                    Request::sendMessage([
                        'chat_id' => explode(',', config('telegram.admins'))[0],
                        'reply_to_message_id' => $model->message_id,
                        'text' => 'Photo not published to BigCats!',
                        'reply_markup' => new InlineKeyboard([['text' => '❌Delete', 'callback_data' => 'delete']]),
                    ]);
                }
            } catch (Exception $e) {
                Log::error($model->id . ': BigCats photo publishing error: ' . $e->getMessage());
            }
        } else {
            Log::warning($model->id . ': Skipping BigCats publishing - no thumbnail data');
        }

        Log::info($model->id . ': Publishing Flickr photo');
        $response = Http::post(
            'https://maker.ifttt.com/trigger/flickr_photo/with/key/' . config('services.ifttt.webhook_key'),
            [
                'value1' => $model->getCaption(),
                'value2' => $model->source_url ?? 'https://ifttt.com/images/no_image_card.png',
                'value3' => $model->getFileUrl(),
            ]
        );

        if ($response->successful()) {
            $model->status = FlickrPhotoStatus::PUBLISHED;
            $model->published_at = now();
            $model->save();

            if ($model->message_id) {
                Request::editMessageReplyMarkup([
                    'chat_id' => explode(',', config('telegram.admins'))[0],
                    'message_id' => $model->message_id,
                    'reply_markup' => new InlineKeyboard([]),
                ]);
            }

            $connection = BlueskyConnection::where('handle', config('services.bluesky.handle'))->first();
            if ($connection) {
                try {
                    $bluesky = new Bluesky($connection);
                    $bluesky->post(['text' => $model->getCaption()], [['path' => $model->getFilePath()]]);
                } catch (Exception $e) {
                    Log::error($model->id . ': Bluesky post error: ' . $e->getMessage());
                }
            }
        } else {
            // TODO: Make wait and check that the photo is really not published

            Log::error($model->id . ': Flickr photo not published! ' . $response->body());
        }
    }

    /**
     * @param FlickrPhoto[] $models
     *
     * @return void
     */
    private function processPhotos(array $models): void
    {
        foreach ($models as $model) {
            try {
                $this->processPhoto($model);
            } catch (Throwable $e) {
                Log::error($model->id . ': Photo processing failed: ' . $this->errorText($e));
            }
        }
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return void
     */
    private function processPhoto(FlickrPhoto $model): void
    {
        if (empty($model->url)) {
            $this->loadPhotoInfo($model);
            if (empty($model->url)) {
                $this->photosWithoutFile[] = $model;

                return;
            }
        }

        if (empty($model->status) || $model->status == FlickrPhotoStatus::CREATED) {
            $this->excludeByTags($model);
        }

        $model->refresh();
        if (
            empty($model->status)
            || $model->status == FlickrPhotoStatus::CREATED
            || $model->status == FlickrPhotoStatus::PENDING_REVIEW
        ) {
            if (empty($model->filename) || empty($model->classification)) {
                $this->loadPhotoFile($model);
            }

            if (empty($model->filename)) {
                $this->photosWithoutFile[] = $model;

                return;
            }

            if (empty($model->classification) || !empty($model->classification['filename'])) {
                $this->classifyPhoto($model);
            }

            if (!empty($model->classification)) {
                $rejected = true;
                foreach ($model->classification as $classification) {
                    if (isset(
                        self::TAGS[strtolower(str_replace(' ', '', $classification['label']))]
                    )) {
                        $rejected = false;

                        break;
                    }
                }

                if ($rejected && $model->status != FlickrPhotoStatus::PENDING_REVIEW) {
                    $this->rejectPhotoByClassification($model);
                } else {
                    if (empty($model->publish_tags)) {
                        $this->preparePublishTags($model);
                    }

                    if (empty($model->publish_title)) {
                        $this->preparePublishTitle($model);
                    }
                }

                $duplicateResult = null;
                if (empty($model->perceptual_hash)) {
                    $duplicateResult = $this->checkDuplicate($model);
                }

                $model->refresh();
                if (
                    empty($model->status)
                    || $model->status == FlickrPhotoStatus::CREATED
                    || $model->status == FlickrPhotoStatus::PENDING_REVIEW && empty($model->message_id)
                ) {
                    $this->sendPhotoToReview($model);
                }

                if ($duplicateResult && !$duplicateResult['won'] && !empty($model->message_id)) {
                    $this->sendDuplicateReply($model, $duplicateResult['photo']);
                }
            }
        }
    }

    private function checkDuplicate(FlickrPhoto $model): ?array
    {
        $filePath = $model->getFilePath();
        if (empty($filePath) || !File::exists($filePath)) {
            Log::warning($model->id . ': Cannot compute hash - file missing');
            return null;
        }

        $hash = $this->perceptualHash($model);
        if ($hash === null) {
            return null;
        }
        $model->perceptual_hash = $hash;
        $model->save();
        Log::info($model->id . ': Computed perceptual hash: ' . $model->perceptual_hash);

        $threshold = (int) config('services.flickr.hash_threshold', 10);
        $duplicates = FlickrPhoto::whereNotNull('perceptual_hash')
            ->where('id', '!=', $model->id)
            ->whereIn('status', [
                FlickrPhotoStatus::PENDING_REVIEW,
                FlickrPhotoStatus::APPROVED,
                FlickrPhotoStatus::PUBLISHED,
            ])
            ->whereRaw('BIT_COUNT(perceptual_hash ^ ?) <= ?', [$model->perceptual_hash, $threshold])
            ->get();

        if ($duplicates->isEmpty()) {
            return null;
        }

        Log::info($model->id . ': Found ' . $duplicates->count() . ' duplicate(s)');

        $publishedMatch = $duplicates->first(fn ($d) => $d->status == FlickrPhotoStatus::PUBLISHED);
        if ($publishedMatch) {
            $this->handleDuplicate($model, $publishedMatch);
            return null;
        }

        $bestDuplicate = $duplicates->sortByDesc(fn ($d) => $this->getFileSize($d))->first();

        return $this->handleDuplicate($model, $bestDuplicate);
    }

    /** The perceptual hash of the photo's stored file, null when it can't be computed. */
    private function perceptualHash(FlickrPhoto $model): ?int
    {
        try {
            $this->imageHasher ??= new ImageHash(new PerceptualHash());

            return $this->imageHasher->hash($model->getFilePath())->getIntegers()[0];
        } catch (Throwable $e) {
            Log::error($model->id . ': Hash computation failed: ' . $e->getMessage());

            return null;
        }
    }

    private function handleDuplicate(FlickrPhoto $newPhoto, FlickrPhoto $existingPhoto): ?array
    {
        $newSize = $this->getFileSize($newPhoto);
        $existingSize = $this->getFileSize($existingPhoto);
        $hamming = $this->hammingDistance($newPhoto->perceptual_hash, $existingPhoto->perceptual_hash);
        Log::info(sprintf(
            '%s: Duplicate of %s (hamming: %d, new size: %s, existing size: %s, existing status: %s)',
            $newPhoto->id, $existingPhoto->id, $hamming,
            $newSize, $existingSize, $existingPhoto->status->name
        ));

        if ($existingPhoto->status == FlickrPhotoStatus::PUBLISHED) {
            $newPhoto->status = FlickrPhotoStatus::REJECTED_BY_DUPLICATION;
            $newPhoto->save();
            return null;
        }

        if ($newSize > $existingSize) {
            $existingPhoto->status = FlickrPhotoStatus::PENDING_REVIEW;
            $existingPhoto->save();

            $this->sendDuplicateReply($existingPhoto, $newPhoto);
            return ['photo' => $existingPhoto, 'won' => true];
        } else {
            $newPhoto->status = FlickrPhotoStatus::PENDING_REVIEW;
            $newPhoto->save();

            return ['photo' => $existingPhoto, 'won' => false];
        }
    }

    private function getFileSize(FlickrPhoto $model): int
    {
        $path = $model->getFilePath();
        if ($path && File::exists($path)) {
            return File::size($path);
        }
        return 0;
    }

    private function hammingDistance(int $hash1, int $hash2): int
    {
        $xor = $hash1 ^ $hash2;
        $count = 0;
        for ($i = 0; $i < 64; $i++) {
            $count += ($xor >> $i) & 1;
        }
        return $count;
    }

    private function sendDuplicateReply(FlickrPhoto $loser, FlickrPhoto $winner): void
    {
        if (empty($loser->message_id)) {
            return;
        }

        try {
            $text = "Similar to {$winner->id} which is sharper. Consider deleting.";

            $params = [
                'chat_id' => explode(',', config('telegram.admins'))[0],
                'reply_to_message_id' => $loser->message_id,
                'text' => $text,
                'reply_markup' => new InlineKeyboard([
                    ['text' => '❌Delete', 'callback_data' => 'flickr_delete ' . $loser->id],
                ]),
            ];

            Request::sendMessage($params);
        } catch (Exception $e) {
            Log::error($loser->id . ': Failed to send duplicate reply: ' . $e->getMessage());
        }
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return void
     */
    private function excludeByTags(FlickrPhoto $model): void
    {
        $hasTag = !empty(array_intersect_key(self::TAGS, array_flip($model->tags)));

        foreach ($model->tags as $tag) {
            foreach ($this->getExcludedTags() as $excludedTag) {
                if (
                    (!$hasTag && Str::contains($tag, $excludedTag, true))
                    || ($hasTag && $tag == $excludedTag)
                ) {
                    Log::info($model->id . ': Rejected by tag! ' . $excludedTag);
                    $this->rejectByTag($model);

                    return;
                }
            }
        }

        if (!$hasTag) {
           foreach ($this->getExcludedTags() as $excludedTag) {
               if (
                   Str::contains($model->title, $excludedTag, true)
                   || Str::contains($model->description, $excludedTag, true)
               ) {
                   Log::info($model->id . ': Rejected by title ot description! ' . $excludedTag);
                   $this->rejectByTag($model);

                   return;
               }
           }
        }
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return void
     */
    private function rejectByTag(FlickrPhoto $model): void
    {
        $model->status = FlickrPhotoStatus::REJECTED_BY_TAG;
        $model->save();
        $model->deleteFile();

        if ($model->message_id) {
            Request::deleteMessage([
                'chat_id' => explode(',', config('telegram.admins'))[0],
                'message_id' => $model->message_id,
            ]);
        }

        if (FlickrPhoto::where('owner', $model->owner)->whereIn('status', [
            FlickrPhotoStatus::PENDING_REVIEW,
            FlickrPhotoStatus::APPROVED,
            FlickrPhotoStatus::PUBLISHED,
        ])->exists()) {
            try {
                Request::sendMessage([
                    'chat_id' => explode(',', config('telegram.admins'))[0],
                    'text' => implode(' ', $model->tags) . "\n" . $model->url,
                    'reply_markup' => new InlineKeyboard([
                        ['text' => 'Remove Excluded Tag', 'switch_inline_query_current_chat' => 'deleteexcludedtag '],
                    ], [
                        ['text' => '❌Delete', 'callback_data' => 'flickr_delete ' . $model->id],
                        ['text' => '✅Review', 'callback_data' => 'flickr_review ' . $model->id],
                    ]),
                ]);
            } catch (Exception $e) {
                Log::error($model->id . ': Reject by tag message fail! ' . $e->getMessage());
            }
        }
    }

    /**
     * @return FlickrPhoto[]
     */
    private function loadPhotos(bool $byText = false): array
    {
        Log::info('Loading today Flick photos, byText: ' . json_encode($byText));
        $photos = [];
        for ($i = 0; $i < self::TEXT_TAGS_COUNT; $i++) {
            $searchData = [
                'min_upload_date' => now()->subDays(8)->timestamp,
                'sort' => 'date-posted-asc',
                'content_types' => '0',
                'license' => implode(',', array_keys(self::LICENSES)),
                'per_page' => 500,
            ];

            if ($byText) {
                $searchData['text'] = key(array_slice(self::TAGS, $i, 1));
                $searchData['min_upload_date'] = now()->subDays(32)->timestamp;
            } else {
                // Flickr limits search request by 20 tags
                $tags = array_keys(array_slice(self::TAGS, $i * 20, 20));
                if (empty($tags)) {
                    break;
                }

                $searchData['tags'] = implode(',', $tags);
            }

            $response = FlickrLaravelFacade::request('flickr.photos.search', $searchData);

            if ($response->getStatus() == 'ok') {
                $photos = array_merge($photos, array_column($response->photos['photo'], null, 'id'));
            }
        }

        Log::info('Got photos count: ' . count($photos));
        $models = [];
        foreach ($photos as $photo) {
            /** @var FlickrPhoto $model */
            $model = FlickrPhoto::query()->updateOrCreate(['id' => $photo['id']], [
                'secret' => $photo['secret'],
                'owner' => $photo['owner'],
                'title' => $photo['title'],
            ]);

            $models[$photo['id']] = $model;
        }

        return $models;
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return void
     */
    private function loadPhotoInfo(FlickrPhoto $model): void
    {
        $infoResponse = $this->requestPhoto('flickr.photos.getInfo', [
            'photo_id' => $model->id,
            'secret' => $model->secret,
        ]);

        if ($infoResponse) {
            $model->owner_username = $infoResponse->photo['owner']['username'];
            $model->owner_realname = $infoResponse->photo['owner']['realname'];
            $model->description = $infoResponse->photo['description']['_content'];
            $tags = [];
            foreach ($infoResponse->photo['tags']['tag'] as $tag) {
                $tags[] = $tag['_content'];
            }
            $model->tags = $tags;
            $model->url = $infoResponse->photo['urls']['url'][0]['_content'];
            $model->posted_at = Carbon::createFromTimestamp($infoResponse->photo['dates']['posted']);
            $takenAt = Carbon::parse($infoResponse->photo['dates']['taken']);
            $model->taken_at = $takenAt < '1970-01-01' || $takenAt > now()->addWeek() ? now() : $takenAt;

            $model->save();
            Log::info($model->id . ': Loaded photo info: ' . json_encode($infoResponse->photo));
        }
    }

    /**
     * Without a file the photo is left as it was, so the next run starts it over.
     *
     * @param FlickrPhoto $model
     *
     * @return void
     */
    private function loadPhotoFile(FlickrPhoto $model): void
    {
        $sizes = [];
        if (
            empty($model->filename)
            || empty($model->source_url)
            || empty($model->classification)
            || empty($model->thumbnail_url)
        ) {
            $sizes = $this->loadPhotoSizes($model);
        }

        $sources = $this->fileSources($sizes);
        if (empty($model->filename)) {
            if (!$this->downloadPhoto($model, $sources)) {
                Log::error($model->id . ': Photo file not loaded, no available size!');

                return;
            }
        } elseif (empty($model->source_url)) {
            // The stored file may be a smaller size than the largest one, when that one was unavailable
            $model->source_url = Arr::first($sources, fn ($source) => basename($source) == $model->filename)
                ?? Arr::first($sources);
        }

        if (empty($model->classification)) {
            $source = Arr::last($sizes, fn ($size) => $size['width'] < 500 && $size['height'] < 500)['source'] ?? null;
            // classifyPhoto() deletes its small file, so it must not be the photo's own one
            if ($source && basename($source) != $model->filename) {
                $fileName = $this->processFileSource($model, $source);
                if ($fileName) {
                    $model->classification = ['filename' => $fileName];
                }
            }
        }

        if (empty($model->thumbnail_url)) {
            $model->applyThumbnailFromSizes($sizes);
        }

        $model->save();
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return array[] photo files from the smallest to the largest, as Flickr lists them; none for a gone photo
     */
    private function loadPhotoSizes(FlickrPhoto $model): array
    {
        $sizesResponse = $this->requestPhoto('flickr.photos.getSizes', [
            'photo_id' => $model->id,
        ]);

        if (!$sizesResponse) {
            return [];
        }

        Log::info($model->id . ': Loaded photo sizes: ' . json_encode($sizesResponse->sizes));

        // Videos are listed too, with player pages and no sizes
        return array_values(array_filter(
            $sizesResponse->sizes['size'],
            fn ($size) => is_numeric($size['width'] ?? null)
                && is_numeric($size['height'] ?? null)
                && preg_match(self::FILE_ADDRESS, $size['source'] ?? '')
        ));
    }

    /**
     * @param string $method
     * @param array $params
     *
     * @return FlickrResponse|null null if the photo is gone from Flickr
     * @throws RuntimeException if Flickr refuses for a reason that says nothing about the photo
     */
    private function requestPhoto(string $method, array $params): ?FlickrResponse
    {
        $response = FlickrLaravelFacade::request($method, $params);
        if ($response->getStatus() == 'ok') {
            return $response;
        }

        if (in_array((int) $response->code, self::GONE_CODES, true)) {
            return null;
        }

        throw new RuntimeException("$method: $response->code $response->message");
    }

    /**
     * Gives up new photos that Flickr hasn't given for FILE_FAILURES_LIMIT runs. A run that got no more files than it
     * missed isn't counted: the reason can be Flickr's file host, the folder or the PHP settings, not the photos.
     *
     * @return void
     */
    private function countFileFailures(): void
    {
        $failuresCount = count($this->photosWithoutFile);
        if ($failuresCount >= $this->loadedFilesCount) {
            if ($failuresCount) {
                Log::warning("Photos without a file: $failuresCount, loaded: $this->loadedFilesCount, run not counted");
            }

            return;
        }

        $givenUp = [];
        foreach ($this->photosWithoutFile as $model) {
            try {
                if ($this->countFileFailure($model)) {
                    $givenUp[] = $model->url ?: "https://www.flickr.com/photos/$model->owner/$model->id/";
                }
            } catch (Throwable $e) {
                Log::error($model->id . ': File failure not counted: ' . $this->errorText($e));
            }
        }

        if ($givenUp) {
            $this->sendGivenUpPhotos($givenUp);
        }
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return bool whether the photo is given up
     */
    private function countFileFailure(FlickrPhoto $model): bool
    {
        // The status can have been changed in the bot or the admin while the run was going on
        $model->refresh();
        if (!empty($model->status) && $model->status != FlickrPhotoStatus::CREATED) {
            return false;
        }

        $key = 'flickr_photo_file_failures_' . $model->id;
        $count = Cache::get($key, 0) + 1;
        if ($count < self::FILE_FAILURES_LIMIT) {
            Cache::put($key, $count, now()->addDays(30));

            return false;
        }

        $model->status = FlickrPhotoStatus::REMOVED_BY_AUTHOR;
        $model->save();
        Cache::forget($key);
        Log::warning($model->id . ': No file after ' . self::FILE_FAILURES_LIMIT . ' runs, given up');

        return true;
    }

    /**
     * @param string[] $urls
     *
     * @return void
     */
    private function sendGivenUpPhotos(array $urls): void
    {
        $lines = array_slice($urls, 0, 20);
        if (count($urls) > count($lines)) {
            $lines[] = '... and ' . (count($urls) - count($lines)) . ' more, see the log';
        }

        try {
            $response = Request::sendMessage([
                'chat_id' => explode(',', config('telegram.admins'))[0],
                'text' => 'Flickr photos given up, no file after ' . self::FILE_FAILURES_LIMIT . ' runs: '
                    . count($urls) . "\n" . implode("\n", $lines),
                'disable_web_page_preview' => true,
            ]);
            if (!$response->isOk()) {
                Log::error('Given up photos not reported: ' . $response->getDescription());
            }
        } catch (Throwable $e) {
            Log::error('Given up photos not reported: ' . $this->errorText($e));
        }
    }

    /**
     * @param Throwable $e
     *
     * @return string one line, without secrets (a Guzzle message holds the address with the API key)
     */
    private function errorText(Throwable $e): string
    {
        return class_basename($e) . ': ' . Secrets::scrub(trim(preg_replace('/\s+/', ' ', $e->getMessage())));
    }

    /**
     * @param array[] $sizes
     *
     * @return string[] addresses fit for the photo's file, the largest first
     */
    private function fileSources(array $sizes): array
    {
        $sizes = array_filter($sizes, fn ($size) => $size['width'] < 2000 && $size['height'] < 2000);

        return array_column(array_reverse($sizes), 'source');
    }

    /**
     * @param FlickrPhoto $model
     * @param string[] $sources
     *
     * @return bool
     */
    private function downloadPhoto(FlickrPhoto $model, array $sources): bool
    {
        foreach (array_slice(array_unique($sources), 0, self::FILE_ATTEMPTS) as $source) {
            $fileName = $this->processFileSource($model, $source);
            if ($fileName) {
                $model->filename = $fileName;
                $model->source_url = $source;
                $this->loadedFilesCount++;

                return true;
            }
        }

        return false;
    }

    /**
     * @param FlickrPhoto $model
     * @param string $source
     *
     * @return string|null
     */
    private function processFileSource(FlickrPhoto $model, string $source): ?string
    {
        $fileName = basename($source);
        try {
            // Flickr can list a size (often the original) and answer 403 for its file
            $path = Storage::putFileAs('public/flickr', $source, $fileName);
            if ($path && @getimagesize(Storage::path($path))) {
                return $fileName;
            }
            $path && Storage::delete($path);
            Log::warning($model->id . ': Photo size not saved or not an image: ' . $source);
        } catch (Exception $e) {
            Log::warning($model->id . ': Photo size unavailable: ' . $this->errorText($e));
        }

        return null;
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return void
     */
    private function classifyPhoto(FlickrPhoto $model): void
    {
        if (!empty($model->classification['filename'])) {
            $filepath = storage_path('app/public/flickr/' . $model->classification['filename']);
            if (File::exists($filepath)) {
                $image = array_values(unpack('C*', File::get($filepath)));
                File::delete($filepath);
            }
            $model->classification = null;
            $model->save();
        }

        if (empty($image)) {
            $image = array_values(unpack(
                'C*',
                (string) Image::read(File::get($model->getFilePath()))->scaleDown(448, 448)->toJpeg(95)
            ));
        }

        for ($i = 0; $i < 4; $i++) {
            try {
                Log::info($model->id . ': Classification: ' . $model->url);
                $classificationResponse = MyCloudflareAI::runModel([
                    'image' => $image,
                ],  'microsoft/resnet-50');

                Log::info($model->id . ': Classification result: ' . json_encode($classificationResponse));

                if (!empty($classificationResponse['result'])) {
                    $model->classification = $classificationResponse['result'];
                    $model->save();
                }
            } catch (Exception $e) {
                $model->classification = null;

                Log::error($model->id . ': Image classification fail: ' . $e->getMessage());
            }

            // Http requests to CloudflareAI remain in memory, so we need to trigger GC manually
            unset($classificationResponse);
            gc_collect_cycles();

            if (!empty($model->classification)) {
                break;
            }
        }
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return void
     */
    private function rejectPhotoByClassification(FlickrPhoto $model): void
    {
        $model->status = FlickrPhotoStatus::REJECTED_BY_CLASSIFICATION;
        $model->save();

        $response = Request::sendPhoto([
            'chat_id' => explode(',', config('telegram.admins'))[0],
            'caption' => $model->title . "\n" . implode(' ', $model->tags),
            'photo' => $model->getFileUrl(),
            'reply_markup' => new InlineKeyboard([
                ['text' => '✅Review', 'callback_data' => 'flickr_review ' . $model->id],
                ['text' => 'Exclude Tag', 'switch_inline_query_current_chat' => 'excludetag '],
                ['text' => '❌Delete', 'callback_data' => 'flickr_delete ' . $model->id]
            ]),
        ]);

        if ($response->isOk()) {
            Log::info($model->id . ': Classification reject message sent: ' . $response->getResult()->getMessageId());
        } else {
            Log::error($model->id . ': Classification reject message fail! ' . $response->getDescription());
        }
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return void
     */
    private function preparePublishTitle(FlickrPhoto $model): void
    {
        $title = $model->title;
        if (
            empty($title)
            || Str::wordCount($title) == 1 && (
                Str::contains($title, ['img', 'dsc', '_mg', 'dji', 'photo'], true)
                || Str::charAt($title,0) == 'P'
                || is_numeric(Str::charAt($title,0))
            )
        ) {
            $title = $model->description;
        }
        $this->translateText($model, $title);
        if (empty($model->publish_title)) {
            $model->publish_title = Str::ucfirst(trim(explode(' ', $model->publish_tags)[0], '#'));
            $model->save();
        }
    }

    /**
     * Translate the given text to Ukrainian and update the model's publish_title
     */
    public function translateText(FlickrPhoto $model, string $sourceText): void
    {
        try {
            $translator = new Translator(config('deepl.key'));
            $model->publish_title = trim(
                (string)$translator->translateText($sourceText, null, 'uk'),
                self::TITLE_TRIM_CHARS
            );
            $model->save();
        } catch (Exception $e) {
            Log::error($model->id . ': Translation of publish_title failed: ' . $e->getMessage());
        }
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return void
     */
    private function preparePublishTags(FlickrPhoto $model): void
    {
        $tags = [];
        foreach ($model->tags as $tag) {
            if (isset(self::TAGS[$tag])) {
                $tags[] = self::TAGS[$tag];
            }
        }
        if (empty($model->tags)) {
            $i = 0;
            foreach (self::TAGS as $tag => $tagValue) {
                if ($i == self::TEXT_TAGS_COUNT) {
                    break;
                }

                if (
                    Str::contains($model->title, $tag, true)
                    || Str::contains($model->description, $tag, true)
                ) {
                    $tags[] = $tagValue;
                }

                $i++;
            }
        }
        foreach ($model->classification as $classification) {
            $tag = strtolower(str_replace(' ', '', $classification['label']));
            if (isset(self::TAGS[$tag]) && $classification['score'] > 0.8) {
                $tags[] = self::TAGS[$tag];
            }
        }

        $tags = array_unique(explode(' ', implode(' ', $tags)));
        if (
            in_array('#ірбіс', $tags)
            && ($key = array_search('#леопард', $tags)) !== false
        ) {
            unset($tags[$key]);
        }
        if (
            count($tags) > 1
            && ($key = array_search('#пантера', $tags)) !== false
            && !in_array('#леопард', $tags)
            && !in_array('#ягуар', $tags)
        ) {
            unset($tags[$key]);
        }
        if (($key = array_search('', $tags)) !== false) {
            unset($tags[$key]);
        }

        $model->publish_tags = implode(' ', $tags);
        $model->save();
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return void
     */
    private function sendPhotoToReview(FlickrPhoto $model, $isRetry = false): void
    {
        $telegramResult = Request::sendPhoto([
            'chat_id' => explode(',', config('telegram.admins'))[0],
            'caption' => $model->getCaption(),
            'photo' => $model->getFileUrl() . ($isRetry ? '?t=' . time() : ''),
            'reply_markup' => $model->getInlineKeyboard(),
        ]);

        if ($telegramResult->isOk()) {
            $model->message_id = $telegramResult->getResult()->getMessageId();
            $model->status = FlickrPhotoStatus::PENDING_REVIEW;
            $model->save();
        } else {
            Log::error($model->id . ': Send to review failed! ' . $telegramResult->getDescription());
            if (!$isRetry) {
                $this->sendPhotoToReview($model, true);
            }
        }
    }

    /**
     * @param FlickrPhoto $model
     * @param Message|null $message
     *
     * @return void
     */
    public function approve(FlickrPhoto $model, ?Message $message = null): void
    {
        $model->status = FlickrPhotoStatus::APPROVED;
        $model->save();

        if (empty($model->filename)) {
            $this->loadPhotoFile($model);
        }

        $messageId = $message?->getMessageId() ?? $model->message_id;
        if ($messageId) {
            $chatId = $message?->getChat()?->getId()
                ?? explode(',', config('telegram.admins'))[0];
            Request::editMessageReplyMarkup([
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'reply_markup' => new InlineKeyboard([
                    [
                        'text' => '❌Cancel Approval',
                        'callback_data' => 'flickr_cancel ' . $model->id,
                    ],
                ]),
            ]);
        }
    }

    /**
     * @param FlickrPhoto $model
     * @param Message|null $message
     *
     * @return void
     */
    public function decline(FlickrPhoto $model, ?Message $message = null): void
    {
        $model->status = FlickrPhotoStatus::REJECTED_MANUALLY;
        $model->save();

        $this->delete($model, $message);
    }

    /**
     * @param FlickrPhoto $model
     * @param Message|null $message
     *
     * @return void
     */
    public function delete(FlickrPhoto $model, ?Message $message = null): void
    {
        $model->deleteFile();

        $messageId = $message?->getMessageId() ?? $model->message_id;
        if ($messageId) {
            $chatId = $message?->getChat()?->getId()
                ?? explode(',', config('telegram.admins'))[0];
            Request::deleteMessage([
                'chat_id' => $chatId,
                'message_id' => $messageId,
            ]);
        }
    }

    /**
     * @param FlickrPhoto $model
     * @param Message $message
     *
     * @return void
     */
    public function cancel(FlickrPhoto $model, Message $message): void
    {
        $model->status = FlickrPhotoStatus::PENDING_REVIEW;
        $model->save();

        Request::editMessageReplyMarkup([
            'chat_id' => $message->getChat()->getId(),
            'message_id' => $message->getMessageId(),
            'reply_markup' => $model->getInlineKeyboard(),
        ]);
    }

    /**
     * @param FlickrPhoto $model
     * @param Message|null $message
     *
     * @return void
     */
    public function review(FlickrPhoto $model, ?Message $message = null): void
    {
        $model->status = FlickrPhotoStatus::PENDING_REVIEW;
        $model->save();

        $messageId = $message?->getMessageId() ?? $model->message_id;
        if ($messageId) {
            $chatId = $message?->getChat()?->getId()
                ?? explode(',', config('telegram.admins'))[0];
            Request::deleteMessage([
                'chat_id' => $chatId,
                'message_id' => $messageId,
            ]);
        }

        $this->processPhoto($model);
    }

    /**
     * @param FlickrPhoto $model
     *
     * @return array
     */
    public function original(FlickrPhoto $model): array
    {
        return [
            'text' => Str::substr(
                $model->title . "\n" . implode(' ', $model->tags) . "\n" . $model->description,
                0,
                200
            ),
            'show_alert' => true,
        ];
    }

    public function copyright()
    {
        Log::info('Started copyright deletion');
        $models = FlickrPhoto::where('created_at', '>',  now()->subDay()->toDateTimeString())
            ->whereIn('status', [
                FlickrPhotoStatus::CREATED,
                FlickrPhotoStatus::PENDING_REVIEW,
                FlickrPhotoStatus::REJECTED_BY_CLASSIFICATION,
            ]);
        Log::info('Models count: ' . $models->count());

        foreach ($models->get() as $model) {
            if ($model->status == FlickrPhotoStatus::REJECTED_BY_CLASSIFICATION && !empty($model->message_id)) {
                $response = Request::deleteMessage([
                    'chat_id' => explode(',', config('telegram.admins'))[0],
                    'message_id' => $model->message_id,
                ]);
                if ($response->isOk()) {
                    Log::info($model->id . ': Copyright message deleted: ' . $model->message_id);
                }

                $model->message_id = null;
                $model->save();
            } else {
                $errorMessage = $this->checkLicense($model);

                if (!empty($errorMessage) && !empty($model->message_id)) {
                    $response = Request::deleteMessage([
                        'chat_id' => explode(',', config('telegram.admins'))[0],
                        'message_id' => $model->message_id,
                    ]);
                    if ($response->isOk()) {
                        Log::info($model->id . ': Copyright message deleted: ' . $model->message_id);
                    }

                    $model->message_id = null;
                    $model->save();
                }
            }
        }
    }
}
