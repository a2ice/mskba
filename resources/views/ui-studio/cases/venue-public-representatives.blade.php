{{-- #1145 component from b021a2a50b65173d2decbb82aefbc0d86185c1e3; only synthetic public-projection fixtures.
     No database, profile URLs, external images, messages or payment actions.
     Wrappers mirror the two venue show templates; not full-page/source parity. --}}
@php
    $state = $state ?? 'normal';
    $avatar = 'data:image/svg+xml,'.rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 44 44"><rect width="44" height="44" rx="22" fill="#87919c"/><circle cx="22" cy="16" r="7" fill="#ffffff"/><path d="M8 37a14 14 0 0 1 28 0" fill="#ffffff"/></svg>');
    $person = static fn ($name, $roles, $public = true) => [
        'name' => $public ? $name : 'Представитель',
        'url' => $public ? '#' : null,
        'avatar_url' => $avatar,
        'roles' => $roles,
        'is_portal_manager' => in_array('Закреплённый менеджер MSKBA', $roles, true),
    ];
    $agent = $person('Алексей', ['Агент']);
    $manager = $person('Мария', ['Закреплённый менеджер MSKBA']);
    $representatives = match ($state) {
        'agent' => [$agent],
        'manager' => [$manager],
        'combined' => [$person('Алексей', ['Агент', 'Закреплённый менеджер MSKBA'])],
        'private' => [$person('', ['Агент'], false), $manager],
        'long' => [$person('ДемонстрационноеОченьДлинноеИмяПредставителяПлощадки', ['Агент']), $manager],
        'empty' => [],
        default => [$agent, $manager],
    };
@endphp
@if($template === 'mskba_app')
    @include('ui-studio.cases.venue-public-representatives-styles')
@endif
<div class="container" style="max-width:760px;margin-inline:auto;padding-block:16px">
    @if(!empty($representatives))
        @if($template === 'mskba_app')
            <section class="panel app-venue-block app-venue-public-contacts" aria-labelledby="venue-public-representatives-title">
                <header class="app-venue-block__header"><h2 id="venue-public-representatives-title">Представители площадки</h2></header>
                @include('components.venue-public-representatives', ['representatives' => $representatives])
            </section>
        @else
            <section class="venue-show-section" aria-labelledby="venue-public-representatives-title">
                <div class="venue-show-section__heading"><h2 id="venue-public-representatives-title">Представители площадки</h2></div>
                @include('components.venue-public-representatives', ['representatives' => $representatives])
            </section>
        @endif
    @endif
</div>
