{{-- Isolated synthetic data; actual rail and presenter from #1145 b021a2a50b65173d2decbb82aefbc0d86185c1e3.
     Presenter blob: 484da1a756db76044ef8a885e7b8d35435ea3fb8. No database, messages, payments or product actions. --}}
@php
    $state = $state ?? 'customer';
    $date = \Illuminate\Support\Carbon::parse('2026-12-03 15:10:00', 'Europe/Moscow');
    $title = $state === 'long'
        ? 'Аренда №1248 · Спортивный комплекс с очень длинным названием · Основной баскетбольный зал · 12 декабря 19:00–21:00'
        : 'Аренда №1248 · Баскетбольный зал · 12 декабря 19:00–21:00';
    $make = static fn ($id, $name, $preview, $unread, $minutes, $group = null) => [
        'id' => $id,
        'name' => $name,
        'preview' => $preview,
        'unread_count' => $unread,
        'date' => $date->copy()->subMinutes($minutes),
        'url' => '#'. $id,
        'rental_group' => $group,
        'rental_title' => $group === null ? null : $title,
    ];
    $conversationCards = match ($state) {
        'empty' => [],
        'manager', 'long' => [
            $make('rental-demo-customer', 'Заказчик', 'Уточните, пожалуйста, условия аренды.', $state === 'long' ? 100 : 2, 0, 'demo-1248'),
            $make('rental-demo-venue', 'Представитель площадки', 'Время доступно.', 1, 5, 'demo-1248'),
            $make('rental-demo-second', 'Агент', 'По другой заявке ожидаем ответ.', 0, 60, 'demo-1249'),
            $make('direct-demo', 'Игрок', 'До встречи на игре!', 1, 20),
        ],
        default => [
            $make('rental-demo-customer', 'Агент', 'Уточните, пожалуйста, условия аренды.', 2, 0, 'demo-1248'),
            $make('direct-demo', 'Игрок', 'До встречи на игре!', 0, 20),
        ],
    };
    $activeConversationId = $state === 'empty' ? '' : 'rental-demo-customer';
@endphp
<div class="container" style="padding-block:16px;max-width:1000px">
    <aside class="panel app-messages__rail" aria-label="Сообщения" style="max-width:320px;width:100%;margin-inline:auto">
        <header class="app-messages__rail-header"><strong>Сообщения</strong></header>
        <nav class="app-messages__rail-list" aria-label="Диалоги">
            {!! \Illuminate\Support\Facades\View::file(resource_path('themes/mskba_app/views/pages/account/partials/conversation-rail-items.blade.php'), compact('conversationCards', 'activeConversationId'))->render() !!}
        </nav>
    </aside>
</div>
