@php
    use App\Filament\Resources\FlickrPhotoResource;
    use App\Services\Flickr\FlickrPhotoDuplicateFinder;

    $readableLabel = $getReadableLabel();
    $duplicates = $getDuplicateMatches();
    $matchThumbWidth = 32;
    $matchThumbHeight = 24;
@endphp

{{-- Filament's cell wrapper is a flex row, so stack everything in one block: the
     similar-photos line goes under the input at full cell width, never beside it. --}}
<div class="w-full min-w-0">
@include('filament-tables::columns.text-input-column')

@if (filled($readableLabel))
    {{-- The input's value is filled in by Alpine, so it is absent from the HTML; keep a text copy for agents and screen readers. --}}
    <span class="sr-only">{{ $readableLabel }}: {{ filled($getState()) ? $getState() : '(порожньо)' }}</span>
@endif

@if ($duplicates)
    {{-- Inline spacing: Filament's prebuilt CSS has no -mt-2/pb-3 utilities. --}}
    <div
        class="text-xs leading-5 text-gray-600 dark:text-gray-400"
        style="margin-top: -0.5rem; padding: 0 0.75rem 0.75rem;"
        data-flickr-duplicates="{{ $duplicates['total'] }}"
        x-on:click.stop=""
    >
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <span
                class="font-medium text-custom-600 dark:text-custom-400"
                style="--c-400: var(--warning-400); --c-600: var(--warning-600);"
                title="Відстань Хеммінга між pHash (з 64 біт). До {{ $getDuplicateThreshold() }} включно алгоритм вважає повтором."
            >Схожі фото (pHash ≤ {{ $getDuplicateThreshold() }}):</span>

            @foreach ($duplicates['matches'] as $match)
                <span class="inline-flex items-center gap-1">
                    @if (filled($match['image']))
                        <img
                            src="{{ $match['image'] }}"
                            alt="Фото #{{ $match['id'] }}"
                            title="{{ $match['title'] }}"
                            loading="lazy"
                            class="rounded object-cover transition-all cursor-pointer"
                            style="width: {{ $matchThumbWidth }}px; height: {{ $matchThumbHeight }}px;"
                            @foreach (FlickrPhotoResource::previewHoverAttributes($matchThumbWidth, $matchThumbHeight) as $attribute => $handler)
                                {{ $attribute }}="{{ $handler }}"
                            @endforeach
                        />
                    @endif
                    @if (filled($match['url']))
                        <a href="{{ $match['url'] }}" target="_blank" rel="noopener noreferrer" class="underline">#{{ $match['id'] }}</a>
                    @else
                        <span>#{{ $match['id'] }}</span>
                    @endif
                    <span @class(['font-medium text-danger-600 dark:text-danger-400' => $match['status'] === \App\Enums\FlickrPhotoStatus::PUBLISHED])>відстань {{ $match['distance'] }}, {{ FlickrPhotoDuplicateFinder::statusLabel($match['status']) }}</span>
                </span>
            @endforeach

            @if ($duplicates['total'] > count($duplicates['matches']))
                <span>і ще {{ $duplicates['total'] - count($duplicates['matches']) }}</span>
            @endif
        </div>
    </div>
@endif
</div>
