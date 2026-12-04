@php
    $navigation = filament()->getNavigation();
    $tabs = collect($navigation)->flatMap(function ($group) {
        return collect($group->getItems())->flatMap(function ($item) {
            $childItems = collect($item->getChildItems() ?? []);

            return $childItems->isEmpty() ? [$item] : [$item, ...$childItems];
        });
    })->filter(fn ($item): bool => filled($item->getUrl()));
@endphp

@if ($tabs->isNotEmpty())
    <nav class="app-tabs" aria-label="{{ __('Navegação principal') }}">
        <ul class="app-tabs-list">
            @foreach ($tabs as $item)
                @php
                    $isActive = $item->isActive();
                    $icon = $isActive ? ($item->getActiveIcon() ?? $item->getIcon()) : $item->getIcon();
                @endphp

                <li class="shrink-0">
                    <a
                        href="{{ $item->getUrl() }}"
                        @if ($item->shouldOpenUrlInNewTab()) target="_blank" rel="noopener" @endif
                        @class(['app-tab', 'app-tab-active' => $isActive])
                        @if ($isActive) aria-current="page" @endif
                    >
                        @if ($icon)
                            <x-filament::icon :icon="$icon" class="app-tab-icon" />
                        @endif

                        <span>{{ $item->getLabel() }}</span>

                        @if (filled($badge = $item->getBadge()))
                            <x-filament::badge :color="$item->getBadgeColor()" size="sm" :tooltip="$item->getBadgeTooltip()">
                                {{ $badge }}
                            </x-filament::badge>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>
@endif
