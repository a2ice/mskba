@extends('theme::layouts.account', ['title' => $heading])

@php
    $menu = app(\App\Presentation\Navigation\MenuResolver::class)->resolve('account');
    $findSection = function (array $items) use (&$findSection, $sectionKey): ?array {
        foreach ($items as $item) {
            if (! ($item['visible'] ?? true)) {
                continue;
            }
            if (($item['overview'] ?? null) === $sectionKey) {
                return $item;
            }
            if ($found = $findSection($item['children'] ?? [])) {
                return $found;
            }
        }

        return null;
    };
    $section = $findSection($menu);
    $descriptions = [
        'Общие данные' => 'Аватар, никнейм и личные данные',
        'Роли в проекте' => 'Выбор и настройка ролей участия',
        'Команды' => 'Составы и участие в командах',
        'Мероприятия' => 'Игры, тренировки и другие мероприятия',
        'Турниры' => 'Турниры и участие в них',
        'Секции' => 'Занятия и спортивные секции',
        'Лиги' => 'Участие в лигах и сезонах',
        'Бронирования' => 'Заявки и бронирования площадок',
        'Расписание' => 'Управление расписанием площадок',
        'Судейские назначения' => 'Мероприятия и назначения судьи',
        'Статистика' => 'Статистика мероприятий',
        'Материалы' => 'Материалы и публикации',
        'Общие настройки' => 'Оформление, пароль и уведомления',
        'Приватность' => 'Видимость данных и разрешения на взаимодействие',
        'Интерфейс' => 'Настройка кнопки помощи и её расположения',
        'Дашборд' => 'Настройка виджетов личного кабинета',
        'Контакты' => 'Контактные данные и подтверждения',
    ];
@endphp

@section('account-heading')
    @include('theme::pages.account.partials.section-heading', ['heading' => $heading])
@endsection

@section('account-content')
    <div class="app-account-section-tiles">
        @foreach($section['children'] ?? [] as $item)
            @continue(! ($item['visible'] ?? true) || empty($item['url']))
            <a class="panel app-account-section-tile" href="{{ $item['url'] }}">
                <svg aria-hidden="true"><use href="#{{ $item['icon'] ?? 'file-description' }}"/></svg>
                <strong>{{ $item['label'] }}</strong>
                <span>{{ $item['description'] ?? $descriptions[$item['label']] ?? 'Настройки раздела' }}</span>
            </a>
        @endforeach
    </div>
@endsection
