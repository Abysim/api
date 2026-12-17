<?php

namespace App\Filament\Pages;

use App\Enums\NewsStatus;
use App\Models\News;
use App\Services\News\NewsReviewKeyboard;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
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

    /** Opening text shown before "show all". */
    public const EXCERPT = 600;

    protected static ?string $navigationIcon = 'heroicon-o-newspaper';

    protected static ?string $navigationLabel = 'Розгляд новин';

    protected static ?string $title = 'Розгляд новин';

    protected static ?string $slug = 'news-review';

    protected static ?int $navigationSort = -1;

    protected static string $view = 'filament.pages.news-review';

    /** review: items with a review message in the bot (in review or being processed); approved: approved items. */
    #[Url]
    public string $tab = 'review';

    /** old: oldest first, as in the bot's chat; new: newest first. */
    #[Url]
    public string $order = 'old';

    public static function getNavigationBadge(): ?string
    {
        $count = News::query()->where('status', NewsStatus::PENDING_REVIEW)->count();

        return $count ? (string) $count : null;
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['review', 'approved'], true) ? $tab : 'review';
        $this->resetPage();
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

    public function query(?string $tab = null): Builder
    {
        return News::query()->whereIn('status', self::statuses($tab ?? $this->tab));
    }

    public function getItems(): LengthAwarePaginator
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

    public static function imageUrl(News $news): ?string
    {
        return $news->getFileUrl() ?: ($news->media ?: null);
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

        try {
            NewsReviewKeyboard::press($news, $action);
            Notification::make()->title("#$id: $label")->success()->send();
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->title("#$id: $label не вдалося")->body($e->getMessage())->danger()->send();
        }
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
            ->label(fn (array $arguments): string => $arguments['label'] ?? 'Edit')
            ->color('gray')
            ->size('xs')
            ->modalHeading(fn (array $arguments): string => '#' . ($arguments['id'] ?? '') . ': ' . ($arguments['label'] ?? ''))
            ->modalWidth('2xl')
            ->fillForm(function (array $arguments): array {
                $news = News::query()->find($arguments['id'] ?? 0);
                $field = NewsReviewKeyboard::EDITS[$arguments['field'] ?? ''] ?? null;

                return ['value' => ($news && $field) ? $news->{$field} : null];
            })
            ->form(fn (array $arguments): array => [
                TextInput::make('value')
                    ->hiddenLabel()
                    ->required()
                    ->maxLength(($arguments['field'] ?? null) === 'image' ? 1024 : 255),
            ])
            ->action(function (array $data, array $arguments): void {
                $id = (int) ($arguments['id'] ?? 0);
                $field = $arguments['field'] ?? '';
                $news = News::query()->find($id);
                if ($news === null || !isset(NewsReviewKeyboard::EDITS[$field]) || !$this->hasEdit($news, $field)) {
                    Notification::make()->title("#$id: зміну не збережено, стан новини змінився")->warning()->send();

                    return;
                }

                $news->{NewsReviewKeyboard::EDITS[$field]} = $data['value'];
                $news->save();
                Notification::make()->title("#$id: збережено")->success()->send();
            });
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
            'counts' => [
                'review' => $this->query('review')->count(),
                'approved' => $this->query('approved')->count(),
            ],
        ];
    }
}
