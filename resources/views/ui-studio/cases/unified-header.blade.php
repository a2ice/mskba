@php
    $items = collect(['Площадки', 'Лиги', 'Мероприятия', 'Участники', 'Новости', 'Магазин', 'Ещё'])
        ->map(fn ($label, $i) => [
            'label' => $label, 'visible' => true, 'active' => $i === 0, 'url' => '#',
            'children' => in_array($i, [2, 3]) ? [
                ['label' => $i === 2 ? 'Игры' : 'Игроки', 'url' => '#', 'visible' => true, 'active' => false],
                ['label' => $i === 2 ? 'Турниры' : 'Тренеры', 'url' => '#', 'visible' => true, 'active' => false],
            ] : ($label === 'Ещё' ? [
                ['label' => 'Опросы', 'url' => '#', 'visible' => true, 'active' => false],
                ['label' => 'FAQ', 'url' => '#', 'visible' => true, 'active' => false],
            ] : []),
        ])->all();
    $contextItems = ($state ?? 'normal') === 'help-only' ? [] : [
        ['label' => 'Создать', 'placeholder' => 'Создание площадки'],
        ['label' => 'Редактировать', 'url' => '#'],
        ['label' => 'Забронировать', 'placeholder' => 'Бронирование площадки'],
        ['label' => 'Найти похожие', 'url' => '#'],
    ];
@endphp
<div data-unified-header-fixture>
    <header class="site-header app-site-header" data-app-header>
        <div class="container header-inner app-header-inner">
            <a class="brand app-header-brand" href="#" aria-label="MSKBA"><span class="app-header-mark"></span><span>MSK<span class="accent">BA</span></span></a>
            <div class="app-header-actions header-actions"><a class="app-header-favorites" href="#" aria-label="Избранное"><svg aria-hidden="true"><use href="#heart"/></svg><span>4</span></a><a href="#" class="app-header-account">Аккаунт</a></div>
        </div>
    </header>
    <div class="app-context-bar" data-app-context-bar>
        <div class="container app-context-bar__inner">
            <span class="app-context-home-label">Площадки</span>
            <details class="app-context-actions" data-app-context-actions open>
                <summary class="app-context-quick app-context-actions__trigger" aria-label="Меню"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg><span class="app-context-quick__label">Меню</span>@if(($state ?? '') === 'confirmation')<span class="app-context-actions__attention" aria-hidden="true"></span>@endif</summary>
                @include('navigation.mskba-unified-menu', [
                    'items' => $items, 'menuAuthenticated' => true, 'menuNeedsPrivacySetup' => false,
                    'menuAccountUrl' => '#', 'menuLoginUrl' => '#',
                    'contextItems' => $contextItems, 'showAccountConfirmation' => ($state ?? '') === 'confirmation',
                    'confirmationUrl' => '#', 'showShare' => ($state ?? '') !== 'help-only', 'helpContext' => 'venues',
                ])
            </details>
            <span class="app-context-bar__status" data-app-context-status role="status"></span>
        </div>
    </div>
    <main class="container" style="min-height:180vh;padding-block:24px">
        <h1>Площадки</h1>
        <p data-fixture-feedback role="status">Изолированный образец — действия не отправляют запросы.</p>
        @for($i = 1; $i <= 8; $i++)
            <div class="panel" style="margin-block:16px;padding:24px;min-height:100px">Карточка площадки {{ $i }}</div>
        @endfor
    </main>
</div>
@vite('resources/js/ui-studio/unified-header.js')
