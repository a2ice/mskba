@foreach ($items as $action)
    @continue(! ($action['visible'] ?? true))
    @php
        $children = array_values(array_filter($action['children'] ?? [], static fn (array $child): bool => ($child['visible'] ?? true) === true));
        $icon = $action['icon'] ?? match ($action['label']) {
            'Создать', 'Добавить' => 'context-plus',
            'Редактировать' => 'context-edit',
            'Играть' => 'ball',
            'Забронировать' => 'calendar',
            'Найти', 'Найти похожие' => 'search',
            default => 'sliders',
        };
    @endphp
    @if ($children !== [])
        <details class="app-context-actions__nested">
            <summary class="app-unified-menu__icon" aria-label="{{ $action['label'] }}" title="{{ $action['label'] }}">
                <svg aria-hidden="true"><use href="#{{ $icon }}"/></svg>
                <span class="app-unified-menu__sr">{{ $action['label'] }}</span>
            </summary>
            <div class="app-context-actions__nested-links">
                @if (! empty($action['url']))
                    <a href="{{ $action['url'] }}" class="app-unified-menu__icon" aria-label="{{ $action['label'] }}" title="{{ $action['label'] }}"><svg aria-hidden="true"><use href="#{{ $icon }}"/></svg><span class="app-unified-menu__sr">{{ $action['label'] }}</span></a>
                @endif
                @include('navigation.mskba-context-icons', ['items' => $children])
            </div>
        </details>
    @elseif (! empty($action['placeholder']))
        <button type="button" class="app-unified-menu__icon" data-context-placeholder="{{ $action['placeholder'] }}" aria-label="{{ $action['label'] }}" title="{{ $action['label'] }}"><svg aria-hidden="true"><use href="#{{ $icon }}"/></svg><span class="app-unified-menu__sr">{{ $action['label'] }}</span></button>
    @elseif (! empty($action['url']))
        <a class="app-unified-menu__icon" href="{{ $action['url'] }}" aria-label="{{ $action['label'] }}" title="{{ $action['label'] }}"><svg aria-hidden="true"><use href="#{{ $icon }}"/></svg><span class="app-unified-menu__sr">{{ $action['label'] }}</span></a>
    @endif
@endforeach
