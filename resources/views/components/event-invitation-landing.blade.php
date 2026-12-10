@props(['event', 'costTerms' => null, 'invitationLabel' => 'Личное приглашение на мероприятие', 'invitationContext' => null])
@php
    $timezone = config('app.timezone');
    $finished = $event->hasEnded();
    $viewer = auth()->user();
    $wall = app(\App\Modules\Social\Application\Services\SocialWallService::class);
    $participation = app(\App\Modules\Event\Application\Services\EventIdentityParticipationService::class);
    $scope = app(\App\Modules\Invitation\Application\Services\InvitationDiscussionAccess::class);
    $token = request()->session()->get('account_invitation_token');
    $token = is_string($token) ? $token : null;
    $invitationWallAccess = $scope->allows($event, $viewer, $invitationContext, $token);
    $wallCanView = $wall->canViewEvent($event, $viewer) || $invitationWallAccess;
    $wallRouteParams = ['event' => $event->routeIdentifier()] + ($invitationWallAccess ? ['invitation_context' => $invitationContext] : []);
    $currentParticipant = $viewer ? $participation->effectiveParticipant($event, $viewer) : null;
    $confirmedCount = $participation->confirmedIdentityCount($event);
    $venue = $event->venue;
    $court = $event->court;
    $photo = $court?->media?->first(fn ($item) => $item->collection === 'gallery') ?? $venue?->media?->first();
    $venueAddress = $venue?->location?->address;
    $address = app(\App\Modules\Location\Application\Services\AddressDisplayFormatter::class)->format(
        $venueAddress?->full_address ?: $venue?->raw_address,
        $venueAddress?->city,
        $venueAddress?->street,
        $venueAddress?->building,
    );
    $displayDate = $event->starts_at?->setTimezone($timezone) ?? $event->draft_date;
    $dateLabel = $displayDate?->locale('ru')->translatedFormat('j F') ?? 'Дата уточняется';
    $fullDateLabel = $displayDate?->locale('ru')->translatedFormat('j F Y');
    $dateHint = !$finished && \App\Modules\Event\Application\Services\EventTimeComment::isPreliminary($event)
        ? $fullDateLabel."\n".(filled($event->time_comment) ? $event->time_comment : \App\Modules\Event\Application\Services\EventTimeComment::DEFAULT_COMMENT)
        : null;
    $timeLabel = $event->starts_at?->setTimezone($timezone)->format('H:i');
    if ($timeLabel && $event->ends_at) $timeLabel .= '–'.$event->ends_at->setTimezone($timezone)->format('H:i');
    $formats = $event->games->map(fn ($game) => $game->formatLabel())->filter()->unique();
    $formatLabel = $formats->isEmpty() ? $event->type->label() : $formats->join(' / ');
    $priceLabel = $costTerms ? number_format($costTerms['amount_minor'] / 100, $costTerms['amount_minor'] % 100 ? 2 : 0, ',', ' ').' ₽' : ($event->is_paid ? 'Стоимость уточняется' : 'Бесплатно');
    $priceHint = $costTerms && !$finished
        ? ($event->participant_cost_auto
            ? \App\Modules\Event\Application\Services\EventParticipationPricing::PRELIMINARY_HINT
            : 'Стоимость указана за одного участника. Принятие приглашения не является оплатой.')
        : null;
    $publicQuestion = $wall->canAskQuestion($event);
    $owner = $viewer && $event->organizerActor?->user?->canonical()?->id === $viewer->canonical()->id;
    $eventPageAccessible = app(\App\Modules\Event\Application\UseCases\ShowEventHandler::class)->canView($event, app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolveForRequest(request()))
        && (!$event->isPreparationDraft() || $owner);
@endphp
<div class="event-invitation-landing" data-event-invitation-landing data-native-event-page>
    <section @class(['event-invitation-landing__hero', 'event-invitation-landing__hero--with-actions' => isset($actions)]) aria-labelledby="invitation-heading">
        <div class="event-invitation-landing__art" aria-hidden="true">
            <img class="event-invitation-landing__photo" src="{{ asset('images/event-invitations/hero.jpg') }}" alt="">
            <img class="event-invitation-landing__gym" src="{{ asset('images/event-invitations/gym.jpg') }}" alt="">
            <img class="event-invitation-landing__hoop" src="{{ asset('images/event-invitations/hoop.png') }}" alt="">
            <img class="event-invitation-landing__player" src="{{ asset('images/event-invitations/player.png') }}" alt="">
        </div>
        <div class="container event-invitation-landing__hero-content">
            <span class="event-invitation-landing__eyebrow"><svg aria-hidden="true"><use href="#contact-mail"/></svg>{{ $invitationLabel }}</span>
            <h1 id="invitation-heading" @class(['event-invitation-landing__title--long' => mb_strlen($event->title ?? '') > 24])>@if($eventPageAccessible)<a href="{{ route('events.show', $event->routeIdentifier()) }}">{{ $event->title ?: $event->type->label() }}</a>@else{{ $event->title ?: $event->type->label() }}@endif</h1>
            @if(filled($event->description))<p class="event-invitation-landing__description">{{ $event->description }}</p>@endif
            <div class="event-invitation-landing__facts">
                <div class="event-invitation-landing__date-fact"><span class="event-invitation-landing__fact-icon"><svg aria-hidden="true"><use href="#calendar"/></svg></span><div><div class="event-invitation-landing__date-line"><strong @if($fullDateLabel) title="{{ $fullDateLabel }}" @endif>{{ $dateLabel }}</strong>@include('components.event-comment-tooltip', ['commentText' => $dateHint, 'commentLabel' => 'Предварительная дата и время мероприятия'])</div><small>{{ $timeLabel ?: 'Время уточняется' }}</small></div></div>
                <div><span class="event-invitation-landing__fact-icon"><svg aria-hidden="true"><use href="#people"/></svg></span><span><strong>{{ $formatLabel }}</strong><small>Участники: {{ $confirmedCount }}@if(!$finished && $event->max_participants) / {{ $event->max_participants }}@endif</small></span></div>
                <div class="event-invitation-landing__price-fact"><span class="event-invitation-landing__fact-icon"><svg aria-hidden="true"><use href="#currency-ruble"/></svg></span><div><div class="event-invitation-landing__price-line"><strong>{{ $priceLabel }}</strong>@include('components.event-comment-tooltip', ['commentText' => $priceHint, 'commentLabel' => 'Как рассчитана стоимость участия'])</div>@if($costTerms)<small>с участника</small>@endif</div></div>
            </div>
            @if($finished)
                <p class="event-invitation-landing__finished" data-invitation-ended>{{ $event->isClosed() ? 'Мероприятие закрыто' : 'Мероприятие уже состоялось' }}
                    @if($eventPageAccessible)<a href="{{ route('events.show', $event->routeIdentifier()) }}">Подробнее</a>@endif
                </p>
            @endif
        </div>
        <svg class="event-invitation-landing__wave" viewBox="0 0 1440 108" preserveAspectRatio="none" aria-hidden="true"><path class="event-invitation-landing__wave-accent" d="M0 74C240 40 400 112 800 99C1150 92 1300 42 1440 0V108H0Z"/><path class="event-invitation-landing__wave-surface" d="M0 75C180 53 372 100 650 104C1010 115 1290 39 1440 23V108H0Z"/></svg>
    </section>
    @isset($actions)
    <div class="event-invitation-landing__action-band" data-invitation-sticky>
        <div class="container event-invitation-landing__action-inner">
            <div class="event-invitation-landing__actions">{{ $actions }}</div>
            <div class="event-invitation-landing__summary"><strong>@if($finished){{ $event->isClosed() ? 'Закрыто' : 'Мероприятие состоялось' }} · @endif{{ $formatLabel }} · {{ $dateLabel }} @if($timeLabel) · {{ $timeLabel }} @endif</strong><small>{{ $venue?->name ?? 'Место уточняется' }} · {{ $priceLabel }}</small></div>
        </div>
    </div>
    @endisset
    <div class="event-invitation-landing__after">
        <div class="container event-invitation-landing__venue-strip">
            <div class="event-invitation-landing__venue" @if($venue) data-venue-id="{{ $venue->id }}" @endif>
                @if($photo)<img src="{{ $photo->publicUrl() }}" alt="{{ $venue?->name ?? 'Площадка' }}">@endif
                <div>
                    <span class="muted">{{ $finished ? 'Где играли' : 'Где играем' }}</span>
                    @if($venue)<a class="event-invitation-landing__venue-link" href="{{ route('venues.show', $venue->routeIdentifier()) }}">{{ $venue->name }} <svg aria-hidden="true"><use href="#arrow-up-right"/></svg></a>
                    @else <strong>Место уточняется</strong>@endif
                    @if($court)<p>{{ $court->name }}</p>@endif
                    @if($venue && $address)
                        <button type="button" class="app-venue-intro__address" data-venue-map-open aria-label="Показать {{ $address }} на Яндекс Картах"><svg aria-hidden="true"><use href="#pin"/></svg><span>{{ $address }}</span></button>
                    @elseif($venue)
                        <button type="button" class="app-venue-intro__address" data-venue-map-open><svg aria-hidden="true"><use href="#pin"/></svg><span>Посмотреть на карте</span></button>
                    @endif
                    @if($venue?->location?->metroStations?->isNotEmpty())
                        <div class="app-venue-intro__metro" aria-label="Ближайшие станции метро">
                            @foreach($venue->location->metroStations->loadMissing('line') as $station)
                                <span class="app-venue-intro__station"><span class="app-venue-intro__metro-dot" style="--metro-color: {{ preg_match('/\\A#?[0-9A-Fa-f]{6}\\z/D', (string) $station->line?->color) ? '#'.ltrim((string) $station->line->color, '#') : '#758392' }}" aria-hidden="true"></span>{{ $station->name }}</span>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
            <div class="event-invitation-landing__people">
                <strong>Участники <span>{{ $confirmedCount }}@if(!$finished && $event->max_participants) / {{ $event->max_participants }}@endif</span></strong>
                @if($wallCanView)<div class="app-venue-interest-summary__avatars" data-event-audience-avatars aria-hidden="true"></div><a href="{{ $finished ? '#event-report' : '#event-discussion' }}" class="muted" data-event-audience-count>{{ $confirmedCount }} · Участники</a>@endif
                @if(!$finished && $event->max_participants)<span class="badge">{{ max(0, $event->max_participants - $confirmedCount) > 0 ? 'Свободных мест: '.max(0, $event->max_participants - $confirmedCount) : 'Свободных мест нет' }}</span>@endif
            </div>
        </div>
        <div class="container event-invitation-landing__content" id="invitation-response">
            {{ $slot }}
            @if($finished && $wallCanView)
                @include('theme::pages.events.partials.event-report', [
                    'finished'=>true, 'feedbackManager'=>false, 'reportReadOnly'=>true,
                    'reportMedia'=>$event->media()->whereIn('collection',['event_results','event_report_media'])->orderBy('sort_order')->get(),
                    'eventWallCanView'=>true,
                    'reportWallRouteParams'=>$invitationWallAccess ? ['invitation_context'=>$invitationContext] : [],
                    'reportMediaRouteParams'=>$invitationWallAccess ? ['invitation_context'=>$invitationContext] : [],
                ])
                @include('components.event-discussion-delete-dialog', ['isAppTheme' => true])
                @include('components.event-discussion-styles')
            @elseif($wallCanView)
                <div class="app-event-chat-layout venue-play-dialog--app" data-venue-play-page data-event-native-discussion
                    data-venue-play-pane="{{ $event->id }}" data-authenticated="{{ auth()->check() ? '1' : '0' }}"
                    data-event-status="{{ $currentParticipant?->confirmation_version === $event->participation_confirmation_version ? $currentParticipant?->status?->value : 'left' }}"
                    data-event-organizer="{{ $owner ? '1' : '0' }}"
                    data-event-page-url="{{ route('events.show', $event->routeIdentifier()) }}"
                    @if($publicQuestion)
                    data-contextual-action-url="{{ route('contextual.event.stage', $event->routeIdentifier()) }}"
                    data-contextual-contact-required="{{ !$viewer || !app(\App\Modules\Identity\Application\Services\ContextualActionIntents::class)->ready($viewer) ? '1' : '0' }}"
                    @endif
                    data-event-participation-url="{{ route('events.participation', $event->routeIdentifier()) }}"
                    data-event-wall-url="{{ route('events.wall.index', $wallRouteParams) }}"
                    data-event-post-url="{{ route('events.wall.store', $wallRouteParams) }}">
                    <section class="panel event-invitation-landing__panel" id="event-discussion">
                        <h2>Обсуждение</h2>
                        @if($invitationWallAccess && !$viewer && !$publicQuestion)<p>Чтобы написать сообщение, <a href="{{ route('login', ['redirect_to' => route('event-invitations.continue')]) }}">войдите в аккаунт</a>. После входа вернитесь к обсуждению.</p>@endif
                        @include('components.event-discussion', ['chatEvent'=>$event, 'chatCanRespond'=>false, 'chatShowRoster'=>false, 'primaryButton'=>'button primary', 'secondaryButton'=>'button secondary'])
                    </section>
                </div>
                @include('components.event-discussion-delete-dialog', ['isAppTheme' => true])
                @include('components.event-discussion-styles')
            @endif
        </div>
    </div>
</div>
@if($venue)
    @include('theme::partials.venue-map-dialog', ['mapVenue' => null, 'mapShowCurrentVenueLink' => true])
@endif
