@php
    use App\Enums\NewsStatus;
    use App\Filament\Pages\NewsReview;
    use App\Filament\Resources\NewsResource;
    use Illuminate\Support\Str;
@endphp

<x-filament-panels::page>
    <div style="display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center; justify-content: space-between;">
        <x-filament::tabs>
            <x-filament::tabs.item :active="$tab === 'review'" :badge="$counts['review']" wire:click="setTab('review')">
                На розгляді
            </x-filament::tabs.item>
            <x-filament::tabs.item :active="$tab === 'approved'" :badge="$counts['approved']" wire:click="setTab('approved')">
                Схвалені
            </x-filament::tabs.item>
        </x-filament::tabs>

        <div style="display: flex; gap: 0.5rem; align-items: center;">
            <x-filament::button size="sm" color="gray" wire:click="setOrder('{{ $order === 'new' ? 'old' : 'new' }}')">
                {{ $order === 'new' ? 'Спершу нові' : 'Спершу старі' }}
            </x-filament::button>
            <x-filament::button size="sm" color="gray" icon="heroicon-m-arrow-path" wire:click="$refresh">
                Оновити
            </x-filament::button>
        </div>
    </div>

    @forelse ($items as $news)
        @php
            $image = NewsReview::imageUrl($news);
            $content = (string) $news->publish_content;
            $excerpt = Str::limit($content, NewsReview::EXCERPT);
            $host = parse_url((string) $news->link, PHP_URL_HOST);
            $originalTitle = ($news->is_translated && $news->original_title && $news->original_title !== $news->publish_title)
                ? $news->original_title : null;
        @endphp

        <x-filament::section wire:key="news-review-{{ $news->id }}" data-news-review-card="{{ $news->id }}">
            <div style="display: flex; flex-wrap: wrap; gap: 1rem;">
                @if ($image)
                    <div style="flex: 0 0 auto; width: 16rem; max-width: 100%;">
                        <a href="{{ $image }}" target="_blank" rel="noopener noreferrer">
                            <img src="{{ $image }}" alt="Зображення новини #{{ $news->id }}" loading="lazy"
                                 referrerpolicy="no-referrer"
                                 style="width: 100%; max-height: 16rem; object-fit: cover; border-radius: 0.5rem;">
                        </a>
                    </div>
                @endif

                <div style="flex: 1 1 20rem; min-width: 0; display: flex; flex-direction: column; gap: 0.5rem;">
                    <div style="display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; font-size: 0.75rem;" class="text-gray-500 dark:text-gray-400">
                        <a href="{{ NewsResource::getUrl('edit', ['record' => $news]) }}" class="text-primary-600 dark:text-primary-400" style="font-weight: 600;">#{{ $news->id }}</a>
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

                    <div style="font-size: 1.05rem; font-weight: 600; line-height: 1.4;" class="text-gray-950 dark:text-white">
                        {{ $news->publish_title }}
                    </div>
                    @if ($originalTitle)
                        <div style="font-size: 0.8rem;" class="text-gray-500 dark:text-gray-400">{{ $originalTitle }}</div>
                    @endif

                    @if ($news->publish_tags)
                        <div style="font-size: 0.8rem;" class="text-gray-500 dark:text-gray-400">{{ $news->publish_tags }}</div>
                    @endif

                    <div style="font-size: 0.875rem; line-height: 1.5;">
                        @if (Str::length($content) > NewsReview::EXCERPT)
                            <details>
                                <summary style="cursor: pointer; list-style: none; white-space: pre-line;">{{ $excerpt }} <span class="text-primary-600 dark:text-primary-400">Показати весь текст</span></summary>
                                <div style="white-space: pre-line; margin-top: 0.5rem;">{{ $content }}</div>
                            </details>
                        @else
                            <div style="white-space: pre-line;">{{ $content }}</div>
                        @endif
                    </div>

                    <div style="font-size: 0.875rem;">
                        Джерело:
                        @if ($news->link)
                            <a href="{{ $news->link }}" target="_blank" rel="noopener noreferrer" class="text-primary-600 dark:text-primary-400" style="text-decoration: underline;">{{ $news->source ?: $host ?: $news->link }}</a>
                            @if ($news->source && $host)
                                <span class="text-gray-500 dark:text-gray-400">({{ $host }})</span>
                            @endif
                        @else
                            {{ $news->source }}
                        @endif
                    </div>

                    <div style="display: flex; flex-direction: column; gap: 0.375rem; margin-top: 0.25rem;" data-news-review-buttons>
                        @foreach (NewsReview::buttons($news) as $row)
                            <div style="display: flex; flex-wrap: wrap; gap: 0.375rem;">
                                @foreach ($row as $button)
                                    @if (isset($button['action']))
                                        <x-filament::button size="xs" :color="NewsReview::color($button['action'])"
                                            wire:click="press({{ $news->id }}, '{{ $button['action'] }}')"
                                            data-action="{{ $button['action'] }}">
                                            {{ $button['text'] }}
                                        </x-filament::button>
                                    @elseif (isset($button['url']))
                                        <x-filament::button size="xs" color="gray" tag="a" :href="$button['url']" target="_blank" rel="noopener noreferrer">
                                            {{ $button['text'] }}
                                        </x-filament::button>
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
        <x-filament::section>
            <div class="text-gray-500 dark:text-gray-400">Немає новин.</div>
        </x-filament::section>
    @endforelse

    <x-filament::pagination :paginator="$items" />

</x-filament-panels::page>
