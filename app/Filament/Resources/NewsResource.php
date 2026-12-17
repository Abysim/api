<?php

namespace App\Filament\Resources;

use App\Enums\NewsStatus;
use App\Filament\Resources\NewsResource\Pages;
use App\Http\Controllers\NewsController;
use App\Mcp\Secrets;
use App\Models\News;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

class NewsResource extends Resource
{
    protected static ?string $model = News::class;

    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Create')
                    ->columns(['default' => 2, 'md' => 3])
                    ->collapsible()
                    ->visibleOn('create')
                    ->schema([
                        Forms\Components\TextInput::make('platform')
                            ->default('article')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('external_id')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('language')
                            ->required()
                            ->maxLength(2)
                            ->default('en'),
                        Forms\Components\TextInput::make('author')
                            ->default(config('app.name'))
                            ->required()
                            ->maxLength(255),
                        Forms\Components\Select::make('status')
                            ->options(NewsStatus::class)
                            ->default(NewsStatus::PENDING_REVIEW)
                            ->required(),
                    ]),
                Forms\Components\TextInput::make('publish_title')
                    ->maxLength(255)
                    ->columnSpanFull()
                    ->default(null),
                Forms\Components\Textarea::make('publish_content')
                    ->disableGrammarly()
                    ->rows(24)
                    ->columnSpanFull(),
                Forms\Components\Section::make('Information')
                    ->columns(['default' => 2, 'md' => 3])
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        Forms\Components\DatePicker::make('date')
                            ->required(),
                        Forms\Components\TextInput::make('publish_tags')
                            ->maxLength(255)
                            ->default(null),
                        // media can be a Telegram file URL with the bot token: the form shows it masked, keeps the
                        // stored URL while the masked value is left as it is, and refuses any other masked value.
                        Forms\Components\TextInput::make('media')
                            ->maxLength(1024)
                            ->default(null)
                            ->formatStateUsing(fn (?string $state): ?string => Secrets::scrub($state))
                            ->dehydrateStateUsing(fn (?string $state, ?News $record): ?string => self::unmaskMedia($state, $record))
                            ->rule(fn (?News $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                                if (is_string($value) && Secrets::hasPlaceholder($value) && self::unmaskMedia($value, $record) === $value) {
                                    $fail('Адреса містить приховане значення. Вставте нову адресу повністю.');
                                }
                            })
                            ->columnSpan(['default' => 2, 'md' => 1]),
                        Forms\Components\TextInput::make('source')
                            ->maxLength(255)
                            ->hiddenLabel(),
                        Forms\Components\TextInput::make('link')
                            ->maxLength(1024)
                            ->hiddenLabel(),
                        Forms\Components\Toggle::make('is_auto')
                            ->inlineLabel(),
                        Forms\Components\Toggle::make('is_translated')
                            ->inlineLabel(),
                        Forms\Components\Toggle::make('is_deep')
                            ->inlineLabel(),
                        Forms\Components\Toggle::make('is_deepest')
                            ->inlineLabel(),
                        Forms\Components\Textarea::make('analysis')
                            ->disableGrammarly()
                            ->rows(12)
                            ->columnSpanFull(),
                    ]),
            ])
            ->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->searchable(),
                Tables\Columns\TextColumn::make('date')
                    ->date('d.m.Y')
                    ->sortable(),
                Tables\Columns\TextColumn::make('publish_title')
                    ->searchable(),
                Tables\Columns\TextColumn::make('publish_tags')
                    ->searchable(),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (NewsStatus $state): string => match ($state) {
                        NewsStatus::PENDING_REVIEW => 'warning',
                        NewsStatus::APPROVED => 'success',
                        NewsStatus::REJECTED_MANUALLY => 'danger',
                        NewsStatus::REJECTED_AS_OFF_TOPIC => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('posted_at')
                    ->dateTime()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\ViewColumn::make('review_actions')
                    ->label('')
                    ->disabledClick()
                    ->view('filament.tables.columns.news-review-actions'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        NewsStatus::PENDING_REVIEW->value => 'Pending Review',
                        NewsStatus::APPROVED->value => 'Approved',
                        NewsStatus::REJECTED_MANUALLY->value => 'Rejected Manually',
                        NewsStatus::REJECTED_AS_OFF_TOPIC->value => 'Rejected Off-topic',
                    ])
                    ->default(NewsStatus::PENDING_REVIEW->value),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
                Tables\Actions\BulkAction::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $controller = app(NewsController::class);
                        foreach ($records as $record) {
                            $controller->approve($record);
                        }
                    })
                    ->deselectRecordsAfterCompletion()
                    ->visible(fn (Tables\Contracts\HasTable $livewire): bool =>
                        ($livewire->getTableFilterState('status')['value'] ?? null)
                            == NewsStatus::PENDING_REVIEW->value
                    ),
                Tables\Actions\BulkAction::make('decline')
                    ->label('Decline')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $controller = app(NewsController::class);
                        foreach ($records as $record) {
                            $controller->decline($record);
                        }
                    })
                    ->deselectRecordsAfterCompletion()
                    ->visible(fn (Tables\Contracts\HasTable $livewire): bool =>
                        ($livewire->getTableFilterState('status')['value'] ?? null)
                            == NewsStatus::PENDING_REVIEW->value
                    ),
                Tables\Actions\BulkAction::make('offtopic')
                    ->label('Off-topic')
                    ->icon('heroicon-o-no-symbol')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $controller = app(NewsController::class);
                        foreach ($records as $record) {
                            $controller->offtopic($record);
                        }
                    })
                    ->deselectRecordsAfterCompletion()
                    ->visible(fn (Tables\Contracts\HasTable $livewire): bool =>
                        ($livewire->getTableFilterState('status')['value'] ?? null)
                            == NewsStatus::PENDING_REVIEW->value
                    ),
                Tables\Actions\BulkAction::make('publish')
                    ->label('Publish')
                    ->icon('heroicon-o-arrow-up-on-square')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $controller = app(NewsController::class);
                        foreach ($records as $record) {
                            $controller->publishArticle($record);
                        }
                    })
                    ->deselectRecordsAfterCompletion()
                    ->visible(fn (Tables\Contracts\HasTable $livewire): bool =>
                        ($livewire->getTableFilterState('status')['value'] ?? null)
                            == NewsStatus::APPROVED->value
                    ),
                Tables\Actions\BulkAction::make('sendToReview')
                    ->label('Send to Review')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $controller = app(NewsController::class);
                        foreach ($records as $record) {
                            $controller->cancel($record);
                        }
                    })
                    ->deselectRecordsAfterCompletion()
                    ->visible(fn (Tables\Contracts\HasTable $livewire): bool =>
                        ($livewire->getTableFilterState('status')['value'] ?? null)
                            == NewsStatus::APPROVED->value
                    ),
                Tables\Actions\BulkAction::make('restore')
                    ->label('Restore to Review')
                    ->icon('heroicon-o-arrow-path')
                    ->color('info')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $controller = app(NewsController::class);
                        $restored = 0;
                        $queued = 0;
                        foreach ($records as $record) {
                            $result = $controller->restore($record);
                            if ($result === true) {
                                $restored++;
                            } elseif ($result === 'queued') {
                                $queued++;
                            }
                        }

                        $message = $restored > 0 ? "{$restored} restored" : '';
                        if ($queued > 0) {
                            $message .= ($message ? ', ' : '') . "{$queued} queued for media download";
                        }

                        Notification::make()
                            ->title($message ?: 'No articles restored')
                            ->{($restored > 0 || $queued > 0) ? 'success' : 'danger'}()
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion()
                    ->visible(fn (Tables\Contracts\HasTable $livewire): bool =>
                        in_array(
                            $livewire->getTableFilterState('status')['value'] ?? null,
                            [NewsStatus::REJECTED_MANUALLY->value, NewsStatus::REJECTED_AS_OFF_TOPIC->value]
                        )
                    ),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNews::route('/'),
            'create' => Pages\CreateNews::route('/create'),
            'edit' => Pages\EditNews::route('/{record}/edit'),
        ];
    }

    /** The stored media URL when the form sent back its masked form unchanged, else the value as typed. */
    public static function unmaskMedia(?string $value, ?News $record): ?string
    {
        if ($record !== null && $value !== null && $record->media !== null && $value === Secrets::scrub($record->media)) {
            return $record->media;
        }

        return $value;
    }
}
