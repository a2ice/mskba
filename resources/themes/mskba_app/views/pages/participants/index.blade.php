@php
    $categoryTitle = request()->routeIs('participants.players') ? 'Игроки'
        : (request()->routeIs('participants.coaches') ? 'Тренеры' : 'Участники');
    $categoryDescription = 'Поиск участников баскетбольного сообщества.';
    $categoryRootId = 'participants-catalog';
    $categoryView = request('view') === 'list' ? 'list' : 'cards';
    $categoryBaseUrl = url()->current();
    $categoryViewQuery = request()->except(['view', 'page', 'fragment']);
    $categoryResetUrl = $categoryBaseUrl.($categoryView === 'list' ? '?view=list' : '');
    $categorySidebarLabel = 'Навигация и фильтры участников';
    $categoryToolbarCount = 'Найдено участников: '.$participants->total();
    $categoryCompactToolbar = true;
    $categoryToolbarSearch = ['form' => 'participants-category-filter-desktop', 'name' => 'q', 'value' => $filters['q'] ?? '', 'placeholder' => 'Имя или никнейм', 'label' => 'Поиск участников', 'maxlength' => 100];
    $categoryVisibleCount = $participants->count();
    $categoryResultTotal = $participants->total();
    $categoryActiveFilters = new \App\Presentation\Http\CatalogFilterChips($categoryBaseUrl, request()->query());
    $categoryActiveFilters->text('q', $filters['q'] ?? null, 'Поиск: ');
    if ($presetRole === null) $categoryActiveFilters->choice('role', $filters['role'] ?? null, $roleOptions, fn ($role) => $role->value, fn ($role) => $role->label());
    if (isset($personalTagFilter)) $personalTagFilter->chips($categoryActiveFilters);
@endphp
@extends('theme::layouts.category')

@section('category-sidebar')
    <h2>Участники</h2>
    @include('theme::pages.participants.partials.navigation')
    <div class="app-category__separator"></div>
    @include('theme::pages.participants.partials.category-filters', ['scope' => 'desktop'])
@endsection

@section('category-before-items')
    <details class="app-category__mobile-filters panel">
        <summary>Категории и фильтры <span aria-hidden="true">⌄</span></summary>
        <div class="app-category__mobile-filters-body">
            @include('theme::pages.participants.partials.navigation')
            @include('theme::pages.participants.partials.category-filters', ['scope' => 'mobile'])
        </div>
    </details>
@endsection

@section('category-items')
    @forelse($participants as $item)
        <article class="panel app-category__card app-participant-card">
            <div class="app-category__card-body">
                @include('theme::pages.participants.partials.public-avatar', ['avatarUrl' => $item['avatar_url'], 'avatarRestricted' => $item['avatar_restricted'], 'avatarPlaceholderUrl' => $item['avatar_placeholder_url'] ?? null])
                <div class="app-community-card-content">
                <h2>
                    @if($item['url'])
                        <a href="{{ $item['url'] }}">{{ $item['name'] }}</a>
                    @else
                        {{ $item['name'] }}
                    @endif
                </h2>
                @if($item['nickname'] && $item['nickname'] !== $item['name'])<p>{{ '@'.$item['nickname'] }}</p>@endif
                <div class="app-category__badges">
                    @foreach($item['roles'] as $role)
                        <span>{{ $role['label'] }}</span>
                    @endforeach
                </div>
                @if(empty($item['roles']))<p class="muted">Участник</p>@endif
                @if($item['is_own'] ?? false)<span class="badge">Мой профиль</span>@endif
                @if(!empty($item['details']))<p>{{ implode(' · ', $item['details']) }}</p>@endif
                @if(! $item['url'])<p>Профиль закрыт</p>@endif
                </div>
                @if($item['url'])
                    @include('theme::components.personal-note-mount', ['noteType' => 'user', 'noteId' => $item['id'], 'noteTitle' => $item['name'], 'noteMode' => 'card'])
                @endif
                @if(!empty($item['message_recipient_id']))
                    <button class="icon-button" type="button" title="Написать сообщение" aria-label="Написать сообщение" data-direct-message-open data-recipient-id="{{ $item['message_recipient_id'] }}" data-recipient-name="{{ $item['name'] }}"><svg aria-hidden="true"><use href="#message"/></svg></button>
                @endif
            </div>
        </article>
    @empty
        <div class="panel app-category__empty">
            <h2>Участники не найдены</h2>
            <p>Попробуйте изменить поиск или роль.</p>
        </div>
    @endforelse
@endsection

@section('category-after-items')
    @if($participants->getCollection()->contains(fn ($item) => !empty($item['message_recipient_id'])))
        @include('theme::pages.account.partials.direct-message-dialog')
    @endif
    @if($participants->hasPages())
        <div class="app-category__pagination">{{ $participants->links() }}</div>
    @endif
@endsection
