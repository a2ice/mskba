<div class="app-context-actions__menu app-unified-menu" aria-label="Меню сайта">
    <nav class="app-unified-menu__navigation mskba-scroll" aria-label="Основная навигация в меню">
        @foreach ($items as $item)
            @continue(! $item['visible'])
            @php
        $children = array_values(array_filter($item['children'] ?? [], fn (array $child): bool => $child['visible'] ?? false));
            @endphp
            @if ($children !== [])
        <details class="app-header-mobile-group">
            <summary @class(['app-header-mobile-link', 'is-active' => $item['active']])>
                {{ $item['label'] }}
                <svg aria-hidden="true"><use href="#chevron-down"/></svg>
            </summary>
            <div class="app-header-mobile-children">
                @if ($item['url'])
            <a href="{{ $item['url'] }}">Все {{ mb_strtolower($item['label']) }}</a>
                @endif
                @foreach ($children as $child)
            <a href="{{ $child['url'] }}" @if ($child['active']) aria-current="page" @endif>{{ $child['label'] }}</a>
                @endforeach
            </div>
        </details>
            @elseif ($item['url'])
        <a class="app-header-mobile-link" href="{{ $item['url'] }}" @if ($item['active']) aria-current="page" @endif>{{ $item['label'] }}</a>
            @endif
        @endforeach
        <div class="app-header-mobile-account">
            @if($menuAuthenticated)
        <a href="{{ $menuAccountUrl }}"><svg aria-hidden="true"><use href="#user"/></svg> {{ $menuNeedsPrivacySetup ? 'Завершить регистрацию' : 'Личный кабинет' }}</a>
        <a href="{{ $menuMessagesUrl }}"><svg aria-hidden="true"><use href="#message"/></svg> Сообщения</a>
            @else
        <a href="{{ $menuLoginUrl }}" data-auth-trigger><svg aria-hidden="true"><use href="#user"/></svg> Войти в аккаунт</a>
            @endif
        </div>
    </nav>
    <div class="app-unified-menu__actions mskba-scroll" role="group" aria-label="Контекстные действия">
        @include('navigation.mskba-context-icons', ['items' => $contextItems])
        @if ($showAccountConfirmation)
            <a class="app-context-actions__verify app-unified-menu__icon" href="{{ $confirmationUrl }}"
               aria-label="Подтвердить аккаунт" title="Подтвердить аккаунт">
                <svg aria-hidden="true"><use href="#shield-lock"/></svg>
                <span class="app-context-actions__attention" aria-hidden="true"></span>
                <span class="app-unified-menu__sr">Подтвердить аккаунт</span>
            </a>
        @endif
        @if ($showShare)
            <button type="button" class="app-unified-menu__icon" data-app-context-share aria-label="Поделиться" title="Поделиться">
                <svg aria-hidden="true"><use href="#context-share"/></svg>
                <span class="app-unified-menu__sr">Поделиться</span>
            </button>
        @endif
        <button type="button" class="app-unified-menu__icon" data-context-help data-help-context="{{ $helpContext }}" aria-label="Помощь" title="Помощь">
            <svg aria-hidden="true"><use href="#context-help"/></svg>
            <span class="app-unified-menu__sr">Помощь</span>
        </button>
    </div>
</div>
