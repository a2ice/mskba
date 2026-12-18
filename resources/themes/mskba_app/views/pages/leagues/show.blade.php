@extends('theme::layouts.app', ['title' => $league->name])

@section('content')
<section class="container app-league-section" aria-labelledby="league-heading">
    <nav class="app-league-breadcrumbs" aria-label="Навигация по лиге"><a href="{{ route('leagues.index') }}">Лиги</a><span aria-hidden="true">/</span><span>{{ $league->name }}</span></nav>
    @include('components.entity-public-banner', ['bannerUrl' => $league->bannerUrl()])
    <header class="panel app-league-hero">
        @if ($league->logo_path)
            <img class="app-league-logo app-league-logo--large" src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($league->logo_path) }}" alt="">
        @else
            <span class="app-league-logo app-league-logo--large app-league-logo--empty" aria-hidden="true"><svg><use href="#ball"></use></svg></span>
        @endif
        <div>
            <span class="badge">{{ $league->status === 'active' ? 'Действующая лига' : 'Архив лиги' }}</span>
            <div class="app-entity-heading">
                <h1 id="league-heading">{{ $league->name }}</h1>
                @include('theme::partials.entity-edit-link', ['url' => $entityEditUrl ?? null])
            </div>
            @if ($league->description)<p class="app-league-description">{{ $league->description }}</p>@endif
        </div>
    </header>

    <div class="app-league-detail-grid">
        <section class="panel app-league-block" aria-labelledby="league-seasons-heading">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:16px">
                <h2 id="league-seasons-heading">Сезоны</h2>
                @if($canCreateSeason)
                    <a class="button secondary" href="{{ route('leagues.seasons.create', $league->id) }}">Создать сезон</a>
                @endif
            </div>
            @forelse ($league->seasons as $season)
                <div class="personal-note-related-row"><a class="app-league-item" href="{{ route('leagues.seasons.show', [$league->alias, $season->id]) }}">
                    <span><strong>{{ $season->name }}</strong>
                        <small>
                            {{ \App\Support\PublicDate::label($season->starts_on) ?: 'Начало не указано' }}
                            @if ($season->ends_on) — {{ \App\Support\PublicDate::label($season->ends_on) }} @endif
                            · Команд: {{ $season->teams_count }}
                        </small>
                    </span>
                    <span class="badge">{{ $season->status === 'active' ? 'Активный' : 'Архив' }}</span>
                </a>
                @include('theme::components.personal-note-mount', ['noteType' => 'season', 'noteId' => $season->id, 'noteTitle' => $season->name, 'noteMode' => 'card'])</div>
            @empty
                <p class="app-team-card__detail">Сезонов пока нет.</p>
            @endforelse
        </section>

        <section class="panel app-league-block" aria-labelledby="league-teams-heading">
            <h2 id="league-teams-heading">Команды</h2>
            @forelse ($league->teams as $team)
                <a class="app-league-item" href="{{ route('teams.show', $team->routeIdentifier()) }}">
                    <span class="app-league-team">
                        @if ($team->logo?->publicUrl())<img src="{{ $team->logo->publicUrl() }}" alt="" loading="lazy">@endif
                        <strong>{{ $team->name }}</strong>
                    </span>
                </a>
            @empty
                <p class="app-team-card__detail">Команды пока не добавлены.</p>
            @endforelse
        </section>

        <section class="panel app-league-block app-league-block--wide" aria-labelledby="league-tournaments-heading">
            <h2 id="league-tournaments-heading">Турниры</h2>
            @forelse ($league->tournaments as $tournament)
                <a class="app-league-item" href="{{ route('tournaments.show', $tournament->routeIdentifier()) }}">
                    <span><strong>{{ $tournament->title }}</strong>
                        <small>{{ \App\Support\PublicDate::label($tournament->starts_on) ?: 'Дата уточняется' }}</small>
                    </span>
                </a>
            @empty
                <p class="app-team-card__detail">Турниров пока нет.</p>
            @endforelse
        </section>
    </div>
    @include('theme::components.personal-note-mount', ['noteType' => 'league', 'noteId' => $league->id, 'noteTitle' => $league->name, 'noteMode' => 'section'])
</section>
@endsection
