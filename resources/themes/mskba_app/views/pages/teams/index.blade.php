@php
    $title = 'Найти команду';
    $categoryTitle = $title;
    $categoryDescription = 'Подбери команду по формату, составу и наличию свободных мест.';
    $categoryRootId = 'teams-catalog';
    $categoryHeadingId = 'team-catalog-heading';
    $categoryRootClass = 'app-category app-team-section app-team-public';
    $categorySidebarLabel = 'Фильтры команд';
    $categoryView = request('view') === 'list' ? 'list' : 'cards';
    $categoryBaseUrl = route('teams.index');
    $categoryViewQuery = request()->except(['view', 'page', 'fragment']);
    $categoryResetUrl = $categoryBaseUrl.($categoryView === 'list' ? '?view=list' : '');
    $categoryCompactToolbar = true;
    $categoryToolbarSearch = ['form' => 'teams-category-filter-desktop', 'name' => 'q', 'value' => $filters['q'], 'placeholder' => 'Название команды', 'label' => 'Поиск команд'];
    $categoryVisibleCount = $teams->count();
    $categoryResultTotal = $teams->total();
    $categoryActiveFilters = new \App\Presentation\Http\CatalogFilterChips($categoryBaseUrl, request()->query());
    $categoryActiveFilters->text('q', $filters['q'] ?? null, 'Поиск: ')
        ->flag('hiring', $filters['hiring'] ?? false, 'Идёт набор')
        ->choice('sport_type', $filters['sport_type'] ?? null, \App\Modules\Team\Domain\Enums\TeamSportTypeEnum::cases(), fn ($type) => $type->value, fn ($type) => $type->label())
        ->one('member_count', $filters['member_count'] ?? null, ['small'=>'До 5 участников', 'medium'=>'6–10 участников', 'large'=>'От 11 участников'][$filters['member_count'] ?? ''] ?? null);
    if (isset($personalTagFilter)) $personalTagFilter->chips($categoryActiveFilters);
@endphp
@extends('theme::layouts.category')

@section('category-heading-action')
    <div class="app-team-actions">
        @auth <a class="button secondary" href="{{ route('account.teams') }}">Мои команды</a> @endauth
        @can('team-create') <a class="button secondary" href="{{ route('teams.create') }}">Создать команду</a> @endcan
    </div>
@endsection

@section('category-sidebar')
    <h2>Участники</h2>
    @include('theme::pages.participants.partials.navigation')
    <div class="app-category__separator"></div>
    @include('theme::pages.teams.partials.category-filters', ['scope' => 'desktop'])
@endsection

@section('category-before-items')
    <details class="app-category__mobile-filters panel">
        <summary>Категории и фильтры <span aria-hidden="true">⌄</span></summary>
        <div class="app-category__mobile-filters-body">
            @include('theme::pages.participants.partials.navigation')
            @include('theme::pages.teams.partials.category-filters', ['scope' => 'mobile'])
        </div>
    </details>
@endsection

@section('category-items')
            @forelse ($teams as $team)
                <article class="panel app-team-card">
                    <div class="app-team-card__top">
                        @include('theme::pages.teams.partials.public-logo')
                        <div class="app-community-card-content">
                    <div class="app-team-card__title">
                        <h2><a href="{{ route('teams.show', $team->routeIdentifier()) }}">{{ $team->name }}</a></h2>
                        @include('theme::components.personal-note-mount', ['noteType' => 'team', 'noteId' => $team->id, 'noteTitle' => $team->name, 'noteMode' => 'card'])
                        @if ($team->active_hiring_positions_count > 0)
                            <span class="badge success">Идёт набор</span>
                        @endif
                    </div>
                    <div class="app-team-card__sports">
                        @foreach ($team->sportProfiles as $profile)
                            <span class="badge">{{ $profile->sport_type->label() }}</span>
                        @endforeach
                    </div>
                    </div>
                    </div>
                    @if(filled($team->description))
                        <p class="app-team-card__detail">{{ \Illuminate\Support\Str::limit($team->description, 120) }}</p>
                    @endif
                    <p class="app-team-card__detail">Участников: {{ $team->active_memberships_count }}</p>
                    @php
                        $catalogPlayers = $team->memberships->filter(fn ($membership) => $membership->hasSportRole(\App\Modules\Team\Domain\Enums\TeamMemberTypeEnum::PLAYER));
                        $catalogLineups = app(\App\Modules\Team\Application\Services\TeamLineupResolver::class)->resolve($team->sportProfiles, $catalogPlayers);
                    @endphp
                    @if($catalogLineups->isNotEmpty())
                        <p class="app-team-card__detail">{{ $catalogLineups->map(fn ($lineup) => $lineup['label'].': '.$lineup['starters']->count().'/'.$lineup['size'])->implode(' · ') }} — основной состав</p>
                    @endif
                    @if($team->active_hiring_positions_count > 0)
                        <p class="app-team-card__detail">Открытых вакансий: {{ $team->active_hiring_positions_count }} · Мест: {{ $team->hiringPositions->sum(fn ($vacancy) => $vacancy->remainingSpots()) }}</p>
                    @endif
                    <a class="button secondary" href="{{ route('teams.show', $team->routeIdentifier()) }}">Посмотреть команду</a>
                </article>
            @empty
                <section class="panel app-team-empty">
                    <h2>По твоим фильтрам команд пока нет</h2>
                    <p>Измени условия поиска или посмотри все команды.</p>
                    <a class="button secondary" href="{{ route('teams.index') }}">Все команды</a>
                </section>
            @endforelse

@endsection

@section('category-after-items')
    <div class="app-team-pagination">{{ $teams->appends(request()->except('page'))->links() }}</div>
@endsection
