@php
    use App\Enums\NewsStatus;
    use App\Filament\Pages\NewsReview;
    use App\Filament\Resources\NewsResource;

    $muted = 'text-gray-500 dark:text-gray-400';
    $accent = 'text-primary-600 dark:text-primary-400';
@endphp

<x-filament-panels::page>
    {{--
        Phone: the image at full card width (at most 40% of the screen height, so a portrait photo leaves room for
        the text and buttons), buttons sharing each row and wrapping only where a row can't fit (320 px).
        Wide screen: the image in a column beside the text, the buttons no wider than the text needs.
    --}}
    <style>
        .news-review-card { display: flex; flex-direction: column; gap: 0.5rem; overflow-wrap: anywhere; word-break: break-word; }
        .news-review-body { display: flex; flex-direction: column; gap: 0.5rem; min-width: 0; flex: 1 1 auto; }
        .news-review-image { display: block; width: 100%; height: auto; max-height: 40vh; object-fit: contain; border-radius: 0.5rem; }
        .news-review-row { display: flex; flex-wrap: wrap; gap: {{ NewsReview::BUTTON_GAP }}; }
        .news-review-btn { flex: 1 1 0; }
        @media (min-width: 768px) {
            .news-review-card { flex-direction: row; align-items: flex-start; gap: 1rem; }
            .news-review-media { flex: 0 0 16rem; }
            .news-review-image { max-height: 20rem; }
            .news-review-buttons { max-width: 36rem; }
        }
    </style>

    @php
        $orderLabel = $order === 'new' ? 'Порядок: спершу нові' : 'Порядок: спершу старі';
        $tabStyle = 'padding-left: 0.5rem; padding-right: 0.5rem;';
    @endphp
    {{--
        One row on a phone: the tabs (narrower padding) and the sort button. The tabs scroll sideways rather than
        push the button to a row of its own. Tapping the open tab again reloads the list.
    --}}
    <div style="display: flex; flex-wrap: nowrap; gap: 0.5rem; align-items: center; justify-content: space-between;">
        <x-filament::tabs style="margin: 0; min-width: 0;">
            <x-filament::tabs.item :active="$tab === 'filtered'" :badge="$counts['filtered']" wire:click="setTab('filtered')" :style="$tabStyle">
                Відфільтровані
            </x-filament::tabs.item>
            <x-filament::tabs.item :active="$tab === 'unfiltered'" :badge="$counts['unfiltered']" wire:click="setTab('unfiltered')" :style="$tabStyle">
                Не відфільтровані
            </x-filament::tabs.item>
            <x-filament::tabs.item :active="$tab === 'approved'" :badge="$counts['approved']" wire:click="setTab('approved')" :style="$tabStyle">
                Схвалені
            </x-filament::tabs.item>
        </x-filament::tabs>

        {{-- Filament's icon button has a negative margin; margin 0 keeps its tap area off the tabs. --}}
        <x-filament::icon-button
            icon="{{ $order === 'new' ? 'heroicon-m-bars-arrow-down' : 'heroicon-m-bars-arrow-up' }}"
            color="gray"
            size="xl"
            :label="$orderLabel"
            :tooltip="$orderLabel"
            aria-label="{{ $orderLabel }}"
            data-news-review-order
            style="margin: 0; flex: none;"
            wire:click="setOrder('{{ $order === 'new' ? 'old' : 'new' }}')"
        />
    </div>

    @forelse ($items as $news)
        @php
            $image = NewsReview::imageUrl($news);
            $link = NewsReview::safeUrl($news->link);
            $host = $link ? parse_url($link, PHP_URL_HOST) : null;
            $originalTitle = ($news->is_translated && $news->original_title && $news->original_title !== $news->publish_title)
                ? $news->original_title : null;
        @endphp

        <x-filament::section compact wire:key="news-review-{{ $news->id }}" data-news-review-card="{{ $news->id }}">
            <div class="news-review-card">
                @if ($image)
                    <a href="{{ $image }}" target="_blank" rel="noopener noreferrer" class="news-review-media" style="display: block;">
                        <img src="{{ $image }}" alt="Зображення новини #{{ $news->id }}" loading="lazy"
                             referrerpolicy="no-referrer" class="news-review-image">
                    </a>
                @endif

                <div class="news-review-body">
                <div style="display: flex; flex-wrap: wrap; gap: 0.25rem 0.5rem; align-items: center; font-size: 0.75rem;" class="{{ $muted }}">
                    <a href="{{ NewsResource::getUrl('edit', ['record' => $news]) }}" class="{{ $accent }}" style="font-weight: 600;">#{{ $news->id }}</a>
                    <span>{{ $news->date?->format('d.m.Y') }}</span>
                    <span>{{ $news->platform }}</span>
                    <span>{{ $news->language }}</span>
                    @if ($news->status === NewsStatus::BEING_PROCESSED)
                        <x-filament::badge color="gray" size="sm">В обробці</x-filament::badge>
                    @endif
                    @if ($news->is_content_cleaned)
                        <x-filament::badge color="success" size="sm">Очищено</x-filament::badge>
                    @endif
                    @if ($news->is_translated)
                        <x-filament::badge color="success" size="sm">Перекладено</x-filament::badge>
                    @endif
                    @if ($news->is_auto)
                        <x-filament::badge color="info" size="sm">Auto</x-filament::badge>
                    @endif
                    @if ($news->is_deepest)
                        <x-filament::badge color="warning" size="sm">Deepest</x-filament::badge>
                    @elseif ($news->is_deep)
                        <x-filament::badge color="warning" size="sm">Deep</x-filament::badge>
                    @endif
                    @if ($news->analysis_count)
                        <span>аналізів: {{ $news->analysis_count }}</span>
                    @endif
                </div>

                <div style="font-size: 1.05rem; font-weight: 600; line-height: 1.35;" class="text-gray-950 dark:text-white">
                    {{ $news->publish_title }}
                </div>
                @if ($originalTitle)
                    <div style="font-size: 0.8rem;" class="{{ $muted }}">{{ $originalTitle }}</div>
                @endif
                @if ($news->publish_tags)
                    <div style="font-size: 0.8rem;" class="{{ $muted }}">{{ $news->publish_tags }}</div>
                @endif

                <div x-data="{ open: false, long: false }"
                     x-init="$nextTick(() => long = $refs.text.scrollHeight > $refs.text.clientHeight + 2)"
                     style="font-size: 0.875rem; line-height: 1.45;">
                    <div x-ref="text" data-news-review-text
                         :style="open ? 'white-space: pre-line;' : 'white-space: pre-line; display: -webkit-box; -webkit-line-clamp: 6; -webkit-box-orient: vertical; overflow: hidden;'"
                         style="white-space: pre-line; display: -webkit-box; -webkit-line-clamp: 6; -webkit-box-orient: vertical; overflow: hidden;">{{ $news->publish_content }}</div>
                    <button type="button" x-show="long" x-cloak x-on:click="open = !open" class="{{ $accent }}"
                            style="margin-top: 0.25rem; font-size: 0.8rem; padding: 0.5rem 0;"
                            x-text="open ? 'Згорнути' : 'Показати весь текст'">Показати весь текст</button>
                </div>

                <div style="font-size: 0.875rem;">
                    Джерело:
                    @if ($link)
                        <a href="{{ $link }}" target="_blank" rel="noopener noreferrer" class="{{ $accent }}" style="text-decoration: underline;">{{ $news->source ?: $host }}</a>
                        @if ($news->source && $host)
                            <span class="{{ $muted }}">({{ $host }})</span>
                        @endif
                    @else
                        {{ $news->source }}
                    @endif
                </div>

                <div class="news-review-buttons" style="display: flex; flex-direction: column; gap: {{ NewsReview::BUTTON_GAP }};" data-news-review-buttons>
                    @foreach (NewsReview::buttons($news) as $row)
                        <div class="news-review-row">
                            @foreach ($row as $button)
                                @if (isset($button['action']))
                                    <x-filament::button :color="NewsReview::color($button['action'])"
                                        wire:click="press({{ $news->id }}, '{{ $button['action'] }}')"
                                        data-action="{{ $button['action'] }}" class="news-review-btn"
                                        style="{{ NewsReview::BUTTON_STYLE }}">
                                        {{ NewsReview::label($button['text']) }}
                                    </x-filament::button>
                                @elseif (isset($button['url']))
                                    @if ($url = NewsReview::safeUrl($button['url']))
                                        {{-- Filament writes href unescaped (generate_href_html), so it gets an escaped http(s) URL. --}}
                                        <x-filament::button color="gray" tag="a" :href="e($url)" target="_blank" rel="noopener noreferrer"
                                            data-action="url" class="news-review-btn" style="{{ NewsReview::BUTTON_STYLE }}">
                                            {{ NewsReview::label($button['text']) }}
                                        </x-filament::button>
                                    @endif
                                @elseif (isset($button['edit']))
                                    {{ ($this->editAction)(['id' => $news->id, 'field' => $button['edit'], 'label' => $button['text']]) }}
                                @endif
                            @endforeach
                        </div>
                    @endforeach
                </div>
                </div>
            </div>
        </x-filament::section>
    @empty
        <x-filament::section compact>
            <div class="{{ $muted }}">{{ $tab === 'filtered' && $counts['unfiltered'] ? 'Немає відфільтрованих новин. Решта у вкладці «Не відфільтровані».' : 'Немає новин.' }}</div>
        </x-filament::section>
    @endforelse

    <x-filament::pagination :paginator="$items" />
</x-filament-panels::page>
