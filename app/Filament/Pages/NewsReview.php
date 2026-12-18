<?php

namespace App\Filament\Pages;

use App\Enums\NewsStatus;
use App\Mcp\Secrets;
use App\Models\News;
use App\Services\News\NewsReviewKeyboard;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithPagination;

/**
 * News review as in the Telegram bot: one card per item with its image, title, opening text, source and
 * the bot's review keyboard. Each button calls the same NewsController method as the bot's callback, and
 * only while the bot would show it for the item's state.
 */
class NewsReview extends Page
{
    use WithPagination;

    public const PER_PAGE = 20;

    /**
     * A bot button: at least 44 px tall. Lines break only at a space or after the leading emoji (see label()),
     * never inside a word; the font shrinks on narrow screens, and where a row still doesn't fit (320 px) it wraps
     * (class news-review-btn in the view: the row's width shared, never narrower than the longest word).
     */
    public const BUTTON_STYLE = 'min-height: 2.75rem; justify-content: center; '
        . 'white-space: normal; overflow-wrap: normal; word-break: normal; hyphens: none; '
        . 'font-size: clamp(0.75rem, 2.7vw, 0.875rem); line-height: 1.15; '
        . 'padding: 0.125rem 0.25rem;';

    /** Gap between the buttons of a row and between rows: wide enough that Decline and Off-topic aren't hit by mistake. */
    /** Image types an upload may have, with the extension it is saved under. */
    public const UPLOAD_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Telegram takes a photo by URL up to 5 MB. */
    public const UPLOAD_MAX_KB = 5120;

    public const BUTTON_GAP = '0.625rem';

    /**
     * The bot button's text for the page: the same characters, except that a hyphen doesn't break (U+2011) and a
     * trailing emoji stays with its word (U+2060), as "🔄Reset🏴" would otherwise put the flag on its own line.
     */
    public static function label(string $text): string
    {
        $text = str_replace('-', "\u{2011}", $text);

        return (string) preg_replace('/(?<=[\p{L}\p{N})])(?=[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}])/u', "\u{2060}", $text);
    }

    protected static ?string $navigationIcon = 'heroicon-o-newspaper';

    protected static ?string $navigationLabel = 'Розгляд новин';

    protected static ?string $title = 'Розгляд новин';

    protected static ?string $slug = 'news-review';

    protected static ?int $navigationSort = -1;

    protected static string $view = 'filament.pages.news-review';

    /**
     * filtered: items in review (or being processed) that the news-filter skill kept, or that the user already took
     * up; unfiltered: the other items in review, which the filter has not seen yet; approved: approved items.
     */
    public const TABS = ['filtered', 'unfiltered', 'approved'];

    #[Url]
    public string $tab = 'filtered';

    /** old: oldest first, as in the bot's chat; new: newest first. */
    #[Url]
    public string $order = 'old';

    /** No page heading: the tabs say where you are, and a phone keeps the room for the cards. */
    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public static function getNavigationBadge(): ?string
    {
        $count = News::query()->where('status', NewsStatus::PENDING_REVIEW)->count();

        return $count ? (string) $count : null;
    }

    public function setTab(string $tab): void
    {
        $this->tab = self::tab($tab);
        $this->resetPage();
    }

    /** A known tab; the old "review" tab (every item in review) is now split, and its unfiltered half keeps the name. */
    public static function tab(string $tab): string
    {
        return in_array($tab, self::TABS, true) ? $tab : ($tab === 'review' ? 'unfiltered' : 'filtered');
    }

    public function setOrder(string $order): void
    {
        $this->order = $order === 'new' ? 'new' : 'old';
        $this->resetPage();
    }

    /** @return NewsStatus[] */
    public static function statuses(string $tab): array
    {
        return $tab === 'approved'
            ? [NewsStatus::APPROVED]
            : [NewsStatus::PENDING_REVIEW, NewsStatus::BEING_PROCESSED];
    }

    protected function query(?string $tab = null): Builder
    {
        $tab = self::tab($tab ?? $this->tab);
        $query = News::query()->whereIn('status', self::statuses($tab));
        if ($tab === 'approved') {
            return $query;
        }

        $filtered = $this->filteredIds ??= self::filteredIds();

        return $tab === 'filtered'
            ? $query->whereIn('id', $filtered ?: [0])
            : ($filtered ? $query->whereNotIn('id', $filtered) : $query);
    }

    /** @var int[]|null filteredIds() for this request. */
    private ?array $filteredIds = null;

    /**
     * The items in review that count as filtered: ones the news-filter skill kept (the "kept" lists of its run files
     * in storage/app/news-filter/, written by news_apply / apply.php), and ones the user already took up, which the
     * skill leaves alone (cleaned, translated, auto-translating or being processed).
     *
     * @return int[]
     */
    public static function filteredIds(): array
    {
        $kept = self::keptIds();

        return News::query()
            ->whereIn('status', self::statuses('filtered'))
            ->get(['id', 'status', 'is_content_cleaned', 'is_translated', 'is_auto'])
            ->filter(fn (News $news): bool => isset($kept[$news->id])
                || $news->status === NewsStatus::BEING_PROCESSED
                || $news->is_content_cleaned || $news->is_translated || $news->is_auto)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /** @return array<int, true> every id in the "kept" lists of the news-filter run files */
    public static function keptIds(): array
    {
        $kept = [];
        foreach (glob(storage_path('app/news-filter/*.json')) ?: [] as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            foreach (is_array($data['kept'] ?? null) ? $data['kept'] : [] as $id) {
                if (is_int($id) || ctype_digit((string) $id)) {
                    $kept[(int) $id] = true;
                }
            }
        }

        return $kept;
    }

    protected function getItems(): LengthAwarePaginator
    {
        return $this->query()
            ->orderBy('id', $this->order === 'new' ? 'desc' : 'asc')
            ->paginate(self::PER_PAGE);
    }

    /**
     * The buttons the bot's review message has now: its review keyboard while the item is in review or being
     * processed, ❌Cancel Approval once it is approved (NewsController::approve()).
     */
    public static function buttons(News $news): array
    {
        if ($news->status === NewsStatus::APPROVED) {
            return [[['text' => '❌Cancel Approval', 'action' => 'cancel']]];
        }

        if (in_array($news->status, [NewsStatus::PENDING_REVIEW, NewsStatus::BEING_PROCESSED], true)) {
            return NewsReviewKeyboard::rows($news);
        }

        return [];
    }

    public static function color(string $action): string
    {
        return match ($action) {
            'approve', 'publishArticle' => 'success',
            'decline', 'offtopic' => 'danger',
            'cancel', 'reset', 'counter', 'translation' => 'warning',
            default => 'info',
        };
    }

    /**
     * The local copy if there is one. A media URL with a secret in it (the bot token of a Telegram file URL, a key
     * or token in the query) goes through the admin's own image route (NewsReviewImageController), which fetches
     * only https URLs; an http one with a secret isn't shown. Any other media URL only if it is http(s).
     */
    public static function imageUrl(News $news): ?string
    {
        if ($news->getFileUrl()) {
            return $news->getFileUrl();
        }
        if (self::hasSecret($news->media)) {
            return self::isProxiedImage($news->media)
                ? route('filament.admin.news-review.image', ['news' => $news->id])
                : null;
        }

        return self::safeUrl($news->media);
    }

    /** A URL the browser must not see: a Telegram file URL (bot token) or one Secrets::scrub() would mask. */
    public static function hasSecret(?string $url): bool
    {
        return self::isTelegramFileUrl($url) || Secrets::scrub((string) $url) !== (string) $url;
    }

    /** A media URL the image route fetches for the page: https, with a secret in it. */
    public static function isProxiedImage(?string $url): bool
    {
        return self::hasSecret($url) && self::safeUrl($url) !== null && str_starts_with(strtolower(trim((string) $url)), 'https://');
    }

    public static function isTelegramFileUrl(?string $url): bool
    {
        return (bool) preg_match('#^\s*[a-z]*:?/*api\.telegram\.org/file/bot#i', (string) $url);
    }

    /** The URL if it is http(s), for an href or src: a javascript: or data: URL from a news site is dropped. */
    public static function safeUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && parse_url($url, PHP_URL_HOST) ? $url : null;
    }

    /** Press a callback button of the item's review message, as the bot does. */
    public function press(int $id, string $action): void
    {
        $news = News::query()->find($id);
        if ($news === null) {
            Notification::make()->title("Новину #$id не знайдено")->danger()->send();

            return;
        }

        $label = $this->buttonLabel($news, $action);
        if ($label === null) {
            Notification::make()
                ->title("#$id: кнопки «{$action}» вже немає")
                ->body('Стан новини змінився, сторінку оновлено.')
                ->warning()
                ->send();

            return;
        }

        if ($action === 'analysis') {
            // The bot sends the analysis text as a reply; here it opens in a window.
            $this->mountAction('analysis', ['id' => $id]);

            return;
        }

        $jobsBefore = $this->queuedJobs($id);
        try {
            NewsReviewKeyboard::press($news, $action);
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->title("#$id: $label не вдалося")->body(Secrets::scrub($e->getMessage()))->danger()->send();

            return;
        }

        $news->refresh();
        $problem = $this->problem($news, $action, $jobsBefore);
        if ($problem !== null) {
            Notification::make()->title("#$id: $label не спрацювало")->body($problem)->danger()->send();
        } elseif (in_array($action, self::JOB_ACTIONS, true)) {
            Notification::make()->title("#$id: $label: завдання в черзі")->success()->send();
        } else {
            Notification::make()->title("#$id: $label: готово")->success()->send();
        }
    }

    /** What each button leaves behind when it worked. */
    private const RESULT_STATUS = [
        'approve' => NewsStatus::APPROVED,
        'publishArticle' => NewsStatus::PUBLISHED,
        'decline' => NewsStatus::REJECTED_MANUALLY,
        'offtopic' => NewsStatus::REJECTED_AS_OFF_TOPIC,
        'cancel' => NewsStatus::PENDING_REVIEW,
        'reset' => NewsStatus::PENDING_REVIEW,
        'translation' => NewsStatus::PENDING_REVIEW,
    ];

    /** Buttons that queue a job (the controller returns quietly when it has nothing to queue). */
    private const JOB_ACTIONS = ['clean', 'translate', 'auto', 'analyze', 'apply'];

    /** Why the press did not do what the button does, or null if it did. */
    private function problem(News $news, string $action, ?int $jobsBefore): ?string
    {
        if (isset(self::RESULT_STATUS[$action]) && $news->status !== self::RESULT_STATUS[$action]) {
            return $action === 'publishArticle'
                ? 'Статтю не опубліковано на BigCats, новина лишилася схваленою.'
                : 'Статус новини: ' . $news->status->name . '.';
        }

        return match ($action) {
            'deep' => $news->is_deep ? null : 'Deep не ввімкнувся.',
            'deepest' => $news->is_deepest ? null : 'Deepest не ввімкнувся.',
            'counter' => (int) $news->analysis_count === 0 ? null : 'Лічильник не скинувся.',
            default => (in_array($action, self::JOB_ACTIONS, true) && $jobsBefore !== null && $this->queuedJobs($news->id) <= $jobsBefore)
                ? 'Завдання не поставлено в чергу: кнопка вже не діє для цього стану.'
                : null,
        };
    }

    /** Queued jobs for the item, as the MCP tools count them; null where the queue is not the database. */
    private function queuedJobs(int $id): ?int
    {
        if (config('queue.default') !== 'database') {
            return null;
        }

        return DB::table(config('queue.connections.database.table', 'jobs'))->where('payload', 'like', "%i:$id;%")->count();
    }

    private function buttonLabel(News $news, string $action): ?string
    {
        foreach (self::buttons($news) as $row) {
            foreach ($row as $button) {
                if (($button['action'] ?? null) === $action) {
                    return $button['text'];
                }
            }
        }

        return null;
    }

    private function hasEdit(News $news, string $field): bool
    {
        foreach (self::buttons($news) as $row) {
            foreach ($row as $button) {
                if (($button['edit'] ?? null) === $field) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The bot's 🛠️Title, 🛠️Image and 🛠️Tags: its text command sets the field and saves the item. */
    public function editAction(): Action
    {
        return Action::make('edit')
            ->label(fn (array $arguments): string => self::label($arguments['label'] ?? 'Edit'))
            ->color('gray')
            ->extraAttributes(['class' => 'news-review-btn', 'style' => self::BUTTON_STYLE])
            ->modalHeading(fn (array $arguments): string => '#' . ($arguments['id'] ?? '') . ': ' . ($arguments['label'] ?? ''))
            ->modalWidth('2xl')
            ->fillForm(function (array $arguments): array {
                $news = News::query()->find($arguments['id'] ?? 0);
                $field = NewsReviewKeyboard::EDITS[$arguments['field'] ?? ''] ?? null;

                // A Telegram file URL in media carries the bot token: show it masked.
                return ['value' => ($news && $field) ? Secrets::scrub($news->{$field}) : null];
            })
            ->form(fn (array $arguments): array => ($arguments['field'] ?? null) === 'image'
                ? [
                    TextInput::make('value')
                        ->label('Адреса зображення')
                        ->requiredWithout('upload')
                        ->maxLength(1024)
                        ->validationMessages([
                            'required_without' => 'Вкажіть адресу або виберіть файл.',
                            'max' => 'Адреса задовга.',
                        ]),
                    FileUpload::make('upload')
                        ->label('Або файл з пристрою')
                        ->helperText('JPG, PNG або WebP до 5 МБ. Файл замінює адресу.')
                        ->image()
                        ->acceptedFileTypes(array_keys(self::UPLOAD_TYPES))
                        ->maxSize(self::UPLOAD_MAX_KB)
                        ->storeFiles(false)
                        ->validationMessages(self::UPLOAD_MESSAGES),
                ]
                : [
                    TextInput::make('value')
                        ->hiddenLabel()
                        ->required()
                        ->maxLength(255),
                ])
            ->action(function (array $data, array $arguments): void {
                $id = (int) ($arguments['id'] ?? 0);
                $field = $arguments['field'] ?? '';
                $news = News::query()->find($id);
                if ($news === null || !isset(NewsReviewKeyboard::EDITS[$field]) || !$this->hasEdit($news, $field)) {
                    Notification::make()->title("#$id: зміну не збережено, стан новини змінився")->warning()->send();

                    return;
                }

                $upload = $data['upload'] ?? null;
                if (is_array($upload)) {
                    $upload = reset($upload) ?: null;
                }
                if ($field === 'image' && $upload instanceof TemporaryUploadedFile) {
                    $value = self::storeUpload($news, $upload);
                    if ($value === null) {
                        Notification::make()->title("#$id: не збережено")->body(self::UPLOAD_MESSAGES['image'])->warning()->send();

                        return;
                    }
                } else {
                    $value = $data['value'] ?? null;
                    // The image field shows a Telegram file URL masked: sent back as it was, it is the stored URL.
                    if ($field === 'image' && $value !== null && $value === Secrets::scrub($news->media)) {
                        $value = $news->media;
                    }
                    if (Secrets::hasPlaceholder($value)) {
                        Notification::make()->title("#$id: не збережено")->body('Адреса містить приховане значення. Вставте нову адресу повністю.')->warning()->send();

                        return;
                    }
                }

                $attribute = NewsReviewKeyboard::EDITS[$field];
                if ((string) $value === (string) $news->{$attribute}) {
                    // Also what a submit looks like when the chosen file never reached the server.
                    Notification::make()->title("#$id: нічого не змінено")
                        ->body($field === 'image' ? 'Це зображення вже стоїть. Якщо ви вибирали файл, він не завантажився: спробуйте ще раз.' : null)
                        ->warning()->send();

                    return;
                }

                if ($field === 'image') {
                    Cache::forget(News::MEDIA_ERROR_CACHE . $id);
                }
                $news->{$attribute} = $value;
                $news->save();

                if ($field === 'image') {
                    $problem = self::mediaProblem($news);
                    if ($problem !== null) {
                        Notification::make()->title("#$id: зображення збережено, але не показане в Telegram")->body($problem)->warning()->send();

                        return;
                    }
                }

                Notification::make()->title("#$id: збережено")->success()->send();
            });
    }

    /** Messages for the upload field, in the page's language: Laravel has no Ukrainian ones here. */
    public const UPLOAD_MESSAGES = [
        'image' => 'Файл має бути зображенням JPG, PNG або WebP до 5 МБ.',
        'mimetypes' => 'Файл має бути зображенням JPG, PNG або WebP до 5 МБ.',
        'mimes' => 'Файл має бути зображенням JPG, PNG або WebP до 5 МБ.',
        'max' => 'Файл більший за 5 МБ.',
        'file' => 'Файл не завантажився. Спробуйте ще раз.',
        'uploaded' => 'Файл не завантажився. Спробуйте ще раз.',
    ];

    /**
     * Telegram's refusal of the item's new image, or null when its review message took it (or it has none).
     * The model's observer replaces the message's photo on a media change and leaves the refusal in the cache.
     */
    public static function mediaProblem(News $news): ?string
    {
        $error = Cache::pull(News::MEDIA_ERROR_CACHE . $news->id);

        return $error === null ? null : 'Telegram не прийняв зображення: ' . (Secrets::scrub($error) ?: 'без пояснення') . '.';
    }

    /**
     * Saves an image uploaded from the device as news/uploads/{id}-{md5}.{ext} and returns its public address to set
     * as media, as the bot sets a photo sent to it. The file is the item's source, like an outside address:
     * loadMediaFile() and Restore copy it into the working file, which the decline and publish cleanups delete, and
     * the item accepts no other item's upload. The observer deletes it when media changes to something else.
     * Null when the file is not an allowed image or can't be saved.
     */
    public static function storeUpload(News $news, TemporaryUploadedFile $file): ?string
    {
        $contents = $file->get();
        $file->delete();
        if (!is_string($contents) || $contents === '' || strlen($contents) > self::UPLOAD_MAX_KB * 1024) {
            return null;
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $extension = self::UPLOAD_TYPES[$finfo->buffer($contents)] ?? null;
        if ($extension === null) {
            return null;
        }

        $name = (int) $news->id . '-' . md5($contents) . '.' . $extension;
        $dir = storage_path(News::UPLOAD_DIR);
        File::ensureDirectoryExists($dir);
        if (!File::put($dir . '/' . $name, $contents)) {
            return null;
        }

        return News::uploadUrl($name);
    }

    public function analysisAction(): Action
    {
        return Action::make('analysis')
            ->modalHeading(fn (array $arguments): string => '#' . ($arguments['id'] ?? '') . ': аналіз')
            ->modalWidth('3xl')
            ->modalContent(function (array $arguments): HtmlString {
                $analysis = News::query()->find($arguments['id'] ?? 0)?->analysis;

                return new HtmlString('<div style="white-space: pre-wrap; font-size: 0.875rem;">'
                    . e($analysis ?: 'Аналізу немає.') . '</div>');
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Закрити');
    }

    protected function getViewData(): array
    {
        return [
            'items' => $this->getItems(),
            'tab' => self::tab($this->tab),
            'counts' => [
                'filtered' => $this->query('filtered')->count(),
                'unfiltered' => $this->query('unfiltered')->count(),
                'approved' => $this->query('approved')->count(),
            ],
        ];
    }
}
