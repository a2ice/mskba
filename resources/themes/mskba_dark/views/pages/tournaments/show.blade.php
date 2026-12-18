@php
    $breadcrumbs = [
        ['label' => 'Турниры', 'url' => route('tournaments.index')],
        ['label' => $tournament->title],
    ];
    $organizer = $tournament->createdByActor?->user;
    $organizerName = trim(implode(' ', array_filter([
        $organizer?->profile?->first_name,
        $organizer?->profile?->last_name,
    ]))) ?: $organizer?->username ?: 'Организатор';
    $teamsLabel = $tournament->format?->sideSize() === 1 ? 'Участники' : 'Команды';
    $continuous = $tournament->isContinuous();
@endphp

@extends('theme::layouts.section-sidebar', [
    'title' => $tournament->title,
    'sectionId' => 'tournament',
    'sectionClass' => 'tournaments-section tournament-show-section',
    'contentTitle' => $tournament->title,
    'entityEditUrl' => !empty($canEditTournament) ? route('tournaments.manage', $tournament->routeIdentifier()) : null,
    'contentSubtitle' => \App\Support\PublicDate::label($tournament->starts_on).($tournament->ends_on ? ' — '.\App\Support\PublicDate::label($tournament->ends_on) : ($continuous ? ' — без заданной даты окончания' : '')),
    'sidebarLabel' => 'Навигация турнира',
])

@section('section-sidebar')
    <div class="section-sidebar-block">
        <h2 class="section-sidebar-block__title">Турнир</h2>
        <ul class="sidebar-nav nav flex-column">
            <li class="nav-item"><a class="nav-link" href="#overview">Обзор</a></li>
            <li class="nav-item"><a class="nav-link" href="#teams">{{ $teamsLabel }}</a></li>
            <li class="nav-item"><a class="nav-link" href="#games">Игры</a></li>
            <li class="nav-item"><a class="nav-link" href="#table">Таблица</a></li>
            @auth <li class="nav-item"><a class="nav-link" href="#personal-notes">Мои заметки</a></li> @endauth
        </ul>
    </div>
    @if($canManage)
        <div class="section-sidebar-block">
            <h2 class="section-sidebar-block__title">Управление</h2>
            <a class="btn btn--primary btn--sm" href="{{ route('tournaments.manage', $tournament->routeIdentifier()) }}">Управление турниром</a>
        </div>
    @endif
@endsection

@section('section-content')
@include('components.entity-public-banner', ['bannerUrl' => $tournament->bannerUrl()])
    <x-flash-banner />

    <article class="section-card tournament-show-hero mb-4">
        @if($tournament->cover)
            <img class="tournament-show-hero__cover" src="{{ $tournament->cover->publicUrl() }}" alt="Обложка турнира {{ $tournament->title }}">
        @endif
        <span class="eyebrow">Турнир · {{ $tournament->phase()->label() }}</span>
        <p><strong>{{ $tournament->status->label() }}</strong>@if($tournament->format) · {{ $tournament->format->label() }}@endif @if($continuous) · <strong>Открытая лига</strong> · {{ $tournament->round_robin_legs === 2 ? '2 круга' : '1 круг' }}@endif</p>
        @if($continuous && !$tournament->tournament_closed_at)
            <div class="alert {{ $tournament->recruitment_closed_at ? 'alert-info' : 'alert-success' }}">
                <strong>{{ $tournament->recruitment_closed_at ? 'Набор команд закрыт' : 'Набор команд открыт' }}</strong>
                @if(!$tournament->recruitment_closed_at)<br>Новая постоянная команда может присоединиться уже по ходу турнира; недостающие встречи будут добавлены автоматически.@endif
            </div>
        @endif
        <p class="tournament-organizer"><span>Организатор:</span> <button class="tournament-organizer__trigger" type="button" title="Действия для связи с организатором появятся здесь позже" data-tooltip-variant="title" data-tournament-organizer-trigger data-organizer-id="{{ $organizer?->id }}" data-organizer-username="{{ $organizer?->username }}">{{ $organizerName }}</button></p>
        @if($tournament->status_comment)<div class="alert alert-info">{{ $tournament->status_comment }}</div>@endif
        @if($tournament->short_description)<p>{{ $tournament->short_description }}</p>@endif
        @if($tournament->full_description)<div>{!! app(\App\Modules\Content\Application\Services\ContentBodyRenderer::class)->renderPlainText($tournament->full_description) !!}</div>@endif
        @if(session('error'))<div class="alert alert-danger mt-4">{{ session('error') }}</div>@endif

        @auth
            @if($myPendingInvitations->isNotEmpty())
                @foreach($myPendingInvitations as $pendingInvitation)
                    <div class="mt-4"><h2>Приглашение в турнир</h2>@if($pendingInvitation->team)<p>Команда: <strong>{{ $pendingInvitation->team->name }}</strong></p>@endif
                        @if(!$tournament->acceptsAdmissions())<p class="text-muted">Приём участников уже закрыт, принять приглашение больше нельзя.</p>@endif
                        <div class="d-flex gap-2">@if($tournament->acceptsAdmissions())<form method="POST" action="{{ route('tournaments.admissions.respond', [$tournament->routeIdentifier(), $pendingInvitation]) }}">@csrf<input type="hidden" name="decision" value="accepted"><button class="btn btn--primary btn--sm">Принять</button></form>@endif<form method="POST" action="{{ route('tournaments.admissions.respond', [$tournament->routeIdentifier(), $pendingInvitation]) }}">@csrf<input type="hidden" name="decision" value="declined"><button class="btn btn--secondary btn--sm">Отклонить</button></form></div>
                    </div>
                @endforeach
            @elseif($canApplyAsPlayer)
                <span data-tournament-application-cta="{{ $tournament->id }}"><button class="btn btn--primary btn--sm mt-4 js-handler" type="button" data-handler="modal" data-modal-action="open" data-modal-target="tournament-application-role">Подать заявку</button></span>
            @elseif($tournament->recruitment_mode === \App\Modules\Tournament\Domain\Enums\TournamentRecruitmentModeEnum::PREFORMED_TEAMS && $tournament->acceptsAdmissions())
                @if($teamApplicationOptions->isNotEmpty())
                    <form method="POST" action="{{ route('tournaments.admissions.apply', $tournament->routeIdentifier()) }}" class="row g-2 align-items-end mt-4">@csrf
                        <div class="col-md-8"><label class="form-label" for="tournamentTeamApplication">Подать заявку постоянной командой</label><select class="form-select" id="tournamentTeamApplication" name="team_id" required><option value="">Выберите команду</option>@foreach($teamApplicationOptions as $team)<option value="{{ $team->id }}">{{ $team->name }}</option>@endforeach</select></div>
                        <div class="col-md-4"><button class="btn btn--primary w-100" type="submit">Подать заявку командой</button></div>
                    </form>
                @else
                    <p class="form-text mt-4">Чтобы подать заявку командой, нужна активная постоянная команда, которую вы имеете право представлять в турнирах.</p>
                @endif
            @endif
        @else
            @if($tournament->acceptsAdmissions())
                <span data-tournament-application-cta="{{ $tournament->id }}"><button
                    class="btn btn--primary btn--sm mt-4 js-handler"
                    type="button"
                    data-handler="modal"
                    data-modal-action="open"
                    data-modal-target="auth-entry-classic"
                    data-auth-redirect-url="{{ route('tournaments.show', $tournament->routeIdentifier(), false) }}"
                >{{ $tournament->recruitment_mode === \App\Modules\Tournament\Domain\Enums\TournamentRecruitmentModeEnum::PREFORMED_TEAMS ? 'Подать заявку командой' : 'Подать заявку' }}</button></span>
            @endif
        @endauth
    </article>

    @auth
        @if($canApplyAsPlayer && $myPendingInvitations->isEmpty())
            @component('theme::partials.modal.layout', ['id' => 'tournament-application-role'])
                <h2 class="modal_title" id="modal-title-tournament-application-role">В качестве кого?</h2>
                <p class="modal-description">Выберите роль, в которой хотите участвовать в турнире.</p>
                <form method="POST" action="{{ route('tournaments.admissions.apply', $tournament->routeIdentifier()) }}" data-tournament-application-role-form>
                    @csrf
                    <div class="d-grid mb-4">
                        @foreach($admissionRoles as $role)
                            <label class="form-toggle">
                                <input class="form-toggle__input" type="checkbox" name="roles[]" value="{{ $role->value }}" data-tournament-application-role @checked($role === \App\Modules\Tournament\Domain\Enums\TournamentAdmissionRoleEnum::PLAYER)>
                                <span class="form-toggle__control" aria-hidden="true"></span>
                                <strong class="form-toggle__title">{{ $role->label() }}</strong>
                            </label>
                        @endforeach
                    </div>
                    <button class="btn btn--primary" type="submit">Подать заявку</button>
                </form>
            @endcomponent
        @endif
    @endauth

    <section class="section-card mb-4" id="overview"><h2>Обзор</h2><p>{{ $tournament->short_description ?: 'Описание турнира пока не добавлено.' }}</p><div class="d-flex flex-wrap gap-3"><span>{{ $tournament->recruitment_mode === \App\Modules\Tournament\Domain\Enums\TournamentRecruitmentModeEnum::PREFORMED_TEAMS ? 'Команд' : 'Участников' }}: {{ $publicParticipantCount }}</span><span>Матчей: {{ $tournament->matches->count() }}</span><span>Подтверждено результатов: {{ (int) (collect($standings)->sum('played') / 2) }}</span>@if($continuous)<span>{{ $tournament->recruitment_closed_at ? 'Набор закрыт' : 'Набор открыт' }}</span>@endif</div></section>

    <section class="section-card mb-4" id="teams"><h2>{{ $teamsLabel }}</h2>
        @if($tournament->entries->isNotEmpty())<div class="tournament-team-grid">@foreach($tournament->entries as $entry)
            @php($teamLogo = $entry->logoUrl())
            <article class="tournament-team-card"><img class="tournament-team-card__logo" src="{{ $teamLogo }}" alt="Логотип {{ $entry->name }}"><div>@if($entry->team)<a class="tournament-team-card__name" href="{{ route('teams.show', $entry->team->routeIdentifier()) }}">{{ $entry->name }}</a>@else<strong class="tournament-team-card__name">{{ $entry->name }}</strong>@endif<div class="text-muted">{{ $entry->effectiveMembers->count() }} в составе@if($entry->effectiveMembers->isNotEmpty()): {{ $entry->effectiveMembers->map(fn ($member) => trim(($member->profile?->first_name ?? '').' '.($member->profile?->last_name ?? '')) ?: $member->username)->join(', ') }}@endif</div></div></article>
        @endforeach</div>@else<p>Участники ещё не определены.</p>@endif
    </section>

    <section class="section-card mb-4" id="games"><h2>Игры</h2>@forelse($tournament->matches as $match)@php($game = $match->game)@php($sides = $game?->sides?->keyBy('slot'))<div class="border rounded p-3 mb-2"><div><span>#{{ $match->sequence }}</span> <strong>{{ $match->entryA->name }}</strong> <span>{{ $sides?->get('A')?->score ?? '—' }} : {{ $sides?->get('B')?->score ?? '—' }}</span> <strong>{{ $match->entryB->name }}</strong></div><div class="text-muted">{{ $game?->status?->label() ?? 'Не назначена' }}@if($game?->statistics_status === \App\Modules\Event\Domain\Enums\GameStatisticsStatusEnum::CONFIRMED) · результат подтверждён@endif @if($game?->event) · {{ \App\Support\PublicDate::label($game->event->starts_at, ' H:i') }} · {{ $game->event->venue->name }}@if($game->event->booking?->scope) · {{ $game->event->booking->scope->label() }}@endif @endif</div>@if($game?->event)<a class="fc-link" href="{{ route('events.show', $game->event->routeIdentifier()) }}">Открыть игру</a>@endif</div>@empty<p>Матчи ещё не сформированы.</p>@endforelse</section>

    <section class="section-card" id="table"><h2>Турнирная таблица</h2><p class="text-muted mb-2">Учитываются только подтверждённые результаты. Победа — 2 очка, ничья — 1, поражение — 0.</p><div class="table-responsive"><table class="table"><thead><tr><th><span title="Текущая позиция команды в турнирной таблице" data-tooltip-visual>#</span></th><th>Команда</th><th><span title="Сыграно игр" data-tooltip-visual>И</span></th><th><span title="Победы" data-tooltip-visual>В</span></th><th><span title="Ничьи" data-tooltip-visual>Н</span></th><th><span title="Поражения" data-tooltip-visual>П</span></th><th><span title="Забитые и пропущенные мячи" data-tooltip-visual>Мячи</span></th><th><span title="Разница забитых и пропущенных мячей" data-tooltip-visual>Разн.</span></th><th><span title="Турнирные очки" data-tooltip-visual>Очки</span></th></tr></thead><tbody>@foreach($standings as $row)<tr><td>{{ $row['position'] }}</td><td>{{ $row['name'] }}</td><td>{{ $row['played'] }}</td><td>{{ $row['wins'] }}</td><td>{{ $row['draws'] }}</td><td>{{ $row['losses'] }}</td><td>{{ $row['scored'] }}:{{ $row['conceded'] }}</td><td>{{ $row['difference'] > 0 ? '+' : '' }}{{ $row['difference'] }}</td><td><strong>{{ $row['points'] }}</strong></td></tr>@endforeach</tbody></table></div></section>
    @include('components.personal-note-legacy-mount', ['noteType' => 'tournament', 'noteId' => $tournament->id, 'noteTitle' => $tournament->title, 'noteMode' => 'section'])
@endsection