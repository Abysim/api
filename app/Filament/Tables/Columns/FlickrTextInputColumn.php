<?php

namespace App\Filament\Tables\Columns;

use App\Services\Flickr\FlickrPhotoDuplicateFinder;
use Closure;
use Filament\Tables\Columns\TextInputColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Inline-editable text column for the Flickr review table with two additions:
 * - a visually hidden copy of the current value, so agents reading the page
 *   as text see the Ukrainian title/tags (the input's value is set by Alpine
 *   and is otherwise missing from the HTML);
 * - optionally, a compact "similar photos" line under the input (pHash repeats).
 */
class FlickrTextInputColumn extends TextInputColumn
{
    protected string $view = 'filament.tables.columns.flickr-text-input';

    protected string | Closure | null $readableLabel = null;

    protected bool | Closure $showsDuplicates = false;

    /** @var array<int, array{matches: list<array<string, mixed>>, total: int}>|null */
    protected ?array $duplicateMatches = null;

    public function readableLabel(string | Closure | null $label): static
    {
        $this->readableLabel = $label;

        return $this;
    }

    public function getReadableLabel(): ?string
    {
        return $this->evaluate($this->readableLabel);
    }

    public function showDuplicates(bool | Closure $condition = true): static
    {
        $this->showsDuplicates = $condition;

        return $this;
    }

    public function shouldShowDuplicates(): bool
    {
        return (bool) $this->evaluate($this->showsDuplicates);
    }

    /**
     * Matches for one row. All visible rows are resolved in one query the first
     * time any row asks, then reused for the rest of the render.
     *
     * @return array{matches: list<array<string, mixed>>, total: int}|null
     */
    public function getDuplicateMatches(): ?array
    {
        $record = $this->getRecord();
        if (!$record instanceof Model || !$this->shouldShowDuplicates()) {
            return null;
        }

        if ($this->duplicateMatches === null) {
            $records = $this->getLivewire()->getTableRecords();
            $ids = ($records instanceof Collection ? $records : collect($records->items()))
                ->map(fn (Model $row) => $row->getKey())
                ->all();

            if (!in_array($record->getKey(), $ids)) {
                $ids[] = $record->getKey();
            }

            $this->duplicateMatches = app(FlickrPhotoDuplicateFinder::class)->findForIds($ids);
        }

        return $this->duplicateMatches[(int) $record->getKey()] ?? null;
    }

    public function getDuplicateThreshold(): int
    {
        return app(FlickrPhotoDuplicateFinder::class)->threshold();
    }
}
