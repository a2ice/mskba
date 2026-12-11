@php
    use App\Modules\Event\Domain\Enums\EventParticipantRoleEnum;
    use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
    use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum as Permission;
    use App\Modules\Event\Domain\Enums\EventStatusEnum;
    $timezone = config('app.timezone');
    $venue = $event->venue;
    $address = $venue->location?->address?->full_address ?: $venue->raw_address;
    $booking = $event->sourceBooking ?? $event->booking;
    $court = $event->court;
    $bookingCourtLabel = $booking?->court?->name ?? 'Любой зал';
    $courtLabel = $court?->name ?? 'Любой зал';
    $photo = $court?->media?->first(fn ($item) => $item->collection === 'gallery')
        ?? $venue->media->first()
        ?? ($court === null ? $venue->courts->flatMap(fn ($item) => $item->media)->first() : null);
    $owner = auth()->user() && $event->organizerActor?->user?->canonical()?->id === auth()->user()->canonical()->id;
    // The public shell must not expose powers granted only by global admin status.
    $scopedPermissions = auth()->user() ? collect(app(\App\Modules\Contract\Application\Services\EntityContractManager::class)
        ->effectivePermissions(auth()->user(), \App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum::EVENT, $event->id)) : collect();
    $effectivePermissions = $effectivePermissions->intersect($scopedPermissions);
    $canManage = $effectivePermissions->isNotEmpty();
    $editable = !$event->isClosed() && !in_array($event->status, [EventStatusEnum::CANCELLED, EventStatusEnum::COMPLETED], true) && (!$event->ends_at || $event->ends_at->isFuture());
    $canEdit = $editable && $effectivePermissions->contains(Permission::UPDATE_EVENT->value);
    $canPublishTelegram = $effectivePermissions->contains(Permission::MANAGE_TELEGRAM_PUBLICATIONS->value);
    $canInvite = $editable && $event->status === EventStatusEnum::PUBLISHED && $effectivePermissions->contains(Permission::MANAGE_PARTICIPANTS->value);
    $canPersonalInvite = app(\App\Modules\Invitation\Application\Services\EventParticipationInvitationService::class)->canIssue($event, auth()->user());
    $canInvite = $canInvite || ($event->hasEnded() && $canPersonalInvite);
    $canRespond = auth()->check() && $editable && (($owner && $event->status === EventStatusEnum::DRAFT && !$event->starts_at) || ($event->status === EventStatusEnum::PUBLISHED && ($owner || $currentParticipant || $event->visibility->value === 'public')));
    $finished = $event->hasEnded();
    $feedbackManager = !$event->isClosed() && $event->canManageFeedback(auth()->user());
    $canSetClosure = $finished && $effectivePermissions->contains(Permission::COMPLETE_EVENT->value)
        && app(\App\Modules\Event\Application\UseCases\SetEventClosureHandler::class)->supports($event);
    $feedback = $finished && $eventWallCanView ? app(\App\Modules\Social\Application\Services\SocialWallService::class)->reportFeedback($event, auth()->user()) : ['likes'=>0,'can_react'=>false,'reaction'=>null];
    $canJoin = $editable && $eventWallCanView && (($event->status === EventStatusEnum::PUBLISHED && ($event->visibility->value === 'public' || $owner || $currentParticipant)) || ($owner && $event->status === EventStatusEnum::DRAFT && !$event->starts_at));
    $reportMedia = $finished ? $event->media->concat($event->media()->where('collection','event_report_media')->orderBy('sort_order')->get()) : collect();
    $rentalStatusLabel = $booking?->status?->value === 'requested' ? 'На рассмотрении' : $booking?->status?->label();
    $rentalReview = $owner && $event->sourceBooking
        ? app(\App\Modules\VenueBooking\Application\Queries\GetRentalReviewTimeline::class)->handle($event->sourceBooking, auth()->user()) : [];
    $rentalPayment = app(\App\Modules\VenueBooking\Application\Services\EventRentalPaymentSummary::class)
        ->forViewer($event->sourceBooking, auth()->user());
    $externalRental = $event->sourceBooking?->flow === 'external';
    $rentalCreator = $externalRental ? null : $booking?->creatorActor?->user?->canonical();
    $rentalCreatorName = $rentalCreator && app(\App\Modules\Identity\Application\Services\UserPrivacyAccessService::class)->allows($rentalCreator, auth()->user()?->canonical(), \App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum::PROFILE)
        ? ($rentalCreator->nickname ?: $rentalCreator->username ?: 'Организатор') : 'Организатор';
    $venueUrl = route('venues.show', $venue->routeIdentifier());
    $shareUrl = route('events.show', $event->routeIdentifier());
    $confirmedCount = app(\App\Modules\Event\Application\Services\EventIdentityParticipationService::class)->confirmedIdentityCount($event);
    $participants = $event->participants->sortBy(fn ($p) => $p->role === EventParticipantRoleEnum::ORGANIZER ? 0 : 1)->unique(fn ($p) => $p->user?->canonical()?->id ?? $p->user_id);
    $interest = $canManage ? $event->venueInterests->sortByDesc('revision')->first() : null;
    $rentalFeatures = config('features.venue_rental.rental_flow') && config('features.venue_rental.booking_events');
    $rentalViewer = auth()->user()?->canonical();
    $canDetachRental = $owner && $editable && $rentalFeatures && $event->sourceBooking && $booking->starts_at?->isFuture()
        && in_array($event->status, [EventStatusEnum::DRAFT, EventStatusEnum::PUBLISHED], true)
        && !$event->trainingSession()->exists()
        && $rentalViewer->isConfirmed() && !$rentalViewer->isBlocked() && !$rentalViewer->isAnonymized()
        && app(\App\Modules\Identity\Application\Services\VerifiedContactOperationalPermissionGranter::class)->hasVerifiedContact($rentalViewer)
        && ($externalRental
            ? ($booking->status->value === 'confirmed' && data_get($event->booking_snapshot, 'external_record') && data_get($event->booking_snapshot, 'independent_link'))
            : ($booking->flow === 'rental' && in_array((int) $booking->requester_user_id, $rentalViewer->identityIds(), true)
                && in_array($booking->status->value, ['requested','held','confirmed'], true) && !$booking->eventIntent()->exists()));
    $canPrepareRental = $canEdit && ($event->booking_deferred || $canDetachRental)
        && ($event->status === EventStatusEnum::PUBLISHED || ($owner && $event->status === EventStatusEnum::DRAFT && !$event->starts_at));
    $pendingRental = $owner && !$booking ? app(\App\Modules\VenueBooking\Application\Services\ExternalRentalClaimEvents::class)->pendingForEvent($event, $rentalViewer) : null;
    $canStartRental = $canPrepareRental && !$booking && !$pendingRental;
    $policy = $canPrepareRental
        ? \App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy::query()->where('venue_id', $venue->id)->where('active_marker', true)->where('is_enabled', true)->first() : null;
@endphp
@extends('theme::layouts.app', ['title' => $event->title])
@section('content')
<section class="container app-venue-page app-event-page venue-play-dialog--app" data-native-event-page>
    @include('theme::pages.events.partials.publication-tabs')
    @if(session('error') || session('photo_error'))
        <p class="notice" role="alert">{{ session('error') ?: session('photo_error') }}</p>
    @elseif(session('status'))
        <x-flash-banner />
    @elseif($errors->any())
        <p class="notice" role="alert">{{ $errors->first() }}</p>
    @endif
    <div class="app-venue-page__hero-grid">
        <div class="app-venue-gallery panel" data-venue-gallery>
            @if($photo)
                <div class="app-venue-gallery__stage"><img class="app-venue-gallery__slide is-active" src="{{ $photo->publicUrl() }}" alt="{{ $venue->name }}" data-gallery-slide></div>
            @else
                <div class="app-venue-gallery__missing app-event-gallery-placeholder"><svg aria-hidden="true"><use href="#ball"/></svg></div>
            @endif
        </div>
        <div class="app-venue-intro panel app-event-intro">
            <div class="app-venue-intro__badges">
                <span class="badge">{{ $event->type->label() }}</span><span class="badge">{{ $event->visibility->label() }}</span>
                @if($finished)
                <span class="badge app-event-completed">{{ $event->isClosed() ? 'Закрыто' : 'Завершено' }} <span class="app-event-like-tally"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#heart"/></svg><span data-report-like-count role="status" aria-label="Лайков: {{ $feedback['likes'] }}">{{ $feedback['likes'] }}</span></span></span>
                @elseif($event->status !== EventStatusEnum::PUBLISHED)
                <span class="badge">{{ $event->status->label() }}</span>
                @endif
            </div>
            <div class="app-entity-heading"><h1>{{ $event->title }}</h1></div>
            @if($finished)<p class="muted" data-event-closure-status>{{ $event->isClosed() ? 'Мероприятие закрыто' : 'Мероприятие уже состоялось' }}</p>@endif
            @if($event->starts_at)
                <div style="display:flex;align-items:center;flex-wrap:wrap;gap:6px;position:relative;width:100%" data-event-date-row>
                    <strong>{{ $event->starts_at->setTimezone($timezone)->locale('ru')->translatedFormat('j F Y · H:i') }}–{{ $event->ends_at?->setTimezone($timezone)->format('H:i') }}</strong>
                    @include('components.event-preliminary-time-comment', ['timeCommentEvent' => $event])
                </div>
                @include('components.event-participation-price', ['pricingEvent' => $event])
                @if(count($event->proposed_time_options ?? []) > 1)
                    <ul>@foreach($event->proposed_time_options as $option)<li>{{ str_replace('T', ' ', $option['starts_at']) }} · {{ $option['duration_minutes'] }} мин.</li>@endforeach</ul>
                @endif
            @else
                <p>Дата и время не определены</p>
                @include('components.event-participation-price', ['pricingEvent' => $event])
                @if($owner && $editable)<button type="button" class="button secondary" data-event-dialog-open="event-schedule">Указать дату и время</button>@endif
            @endif
            @if(filled($event->description))<p class="app-venue-intro__copy app-event-description">{{ $event->description }}</p>@endif
            @if($eventWallCanView)
            <div class="app-venue-interest-summary__profiles app-event-audience">
                <div class="app-venue-interest-summary__avatars" data-event-audience-avatars aria-hidden="true"></div>
                <a class="app-event-audience-count" href="#event-participants" data-event-audience-count>{{ $confirmedCount }} · Участники</a>
            </div>
            @endif
            <div class="app-venue-intro__actions">
                @if(!$finished && !$event->isClosed() && auth()->check() && ($reconfirmationInvite = app(\App\Modules\Invitation\Application\Services\EventParticipationInvitationService::class)->pendingReconfirmationInvitation($event, auth()->user())))
                    <a class="button primary large" href="{{ route('account.invitations.show', $reconfirmationInvite->public_id) }}">Подтвердить новые условия</a>
                @endif
                @if($canJoin && empty($reconfirmationInvite))<button type="button" class="button primary large" data-event-participate aria-haspopup="dialog">Участвовать</button>@endif
                @if($finished && $eventWallCanView)<a class="button primary large" href="#event-report">Как это было</a>@endif
                @if($event->visibility->value === 'public')<button type="button" class="button secondary large" data-event-dialog-open="event-share">Поделиться</button>@endif
            </div>
        </div>
    </div>
    <nav class="app-venue-page__anchors" aria-label="Разделы мероприятия" data-venue-section-nav>
        <a href="#event-where">{{ $finished ? 'Где играли' : 'Где играем' }}</a><a href="#event-rental">Аренда</a>
        @if($eventWallCanView)<a href="#event-participants">Участники</a>@endif
        <a href="#event-games">Игры</a>
        @if($eventWallCanView)<a href="#event-discussion">Обсуждение</a>@endif
        @if($finished)<a href="#event-report">Как это было</a>@endif
        @auth <a href="#personal-notes">Мои заметки</a> @endauth
    </nav>
    <div class="app-venue-page__columns @unless($canEdit || $canInvite || $interest || $feedbackManager || $owner || $canSetClosure) app-event-page__columns--single @endunless">
        <div class="app-venue-page__sections">
            <section class="panel app-venue-block app-event-where" id="event-where" data-venue-id="{{ $venue->id }}">
                <header class="app-venue-block__header"><h2>{{ $finished ? 'Где играли' : 'Где играем' }}</h2></header>
                <a class="app-event-link" href="{{ $venueUrl }}" target="_blank" rel="noopener noreferrer">{{ $venue->name }}</a>
                <p data-event-rental-court-label>{{ $courtLabel }}</p>
                @if($address)<button type="button" class="app-venue-intro__address" data-venue-map-open aria-label="Посмотреть на карте"><svg aria-hidden="true"><use href="#pin"/></svg><span>{{ $address }}</span></button>@endif
                @if($venue->location?->metroStations?->isNotEmpty())
                    <div class="app-venue-intro__metro" aria-label="Ближайшие станции метро">
                        @foreach($venue->location->metroStations->loadMissing('line') as $station)
                            <span class="app-venue-intro__station">
                                <span class="app-venue-intro__metro-dot"
                                    style="--metro-color: {{ preg_match('/\A#?[0-9A-Fa-f]{6}\z/D', (string) $station->line?->color) ? '#'.ltrim((string) $station->line->color, '#') : '#758392' }}"
                                    aria-hidden="true"></span>{{ $station->name }}
                            </span>
                        @endforeach
                    </div>
                @endif
                <div class="app-event-actions">
                    <a class="button secondary" href="{{ $venueUrl }}" target="_blank" rel="noopener noreferrer">К площадке</a>
                </div>
                @unless($address)<button type="button" class="app-event-link" data-venue-map-open>Посмотреть на карте</button>@endunless
            </section>
            <section class="panel app-venue-block" id="event-rental" data-rental-refresh-url="{{ route('events.show', $event->routeIdentifier()) }}">
                <header class="app-venue-block__header"><h2>Аренда</h2></header>
            @if($booking)
                <div class="app-event-rental-card">
                <button type="button" class="app-venue-activity" data-event-dialog-open="event-booking" aria-haspopup="dialog"><span class="app-venue-activity__meta"><span>{{ $booking->starts_at?->setTimezone($timezone)->format('d.m.Y H:i') }}–{{ $booking->ends_at?->setTimezone($timezone)->format('H:i') }}</span><span class="badge" @if($rentalReview) style="visibility:hidden" aria-hidden="true" @endif data-event-rental-status="{{ $booking->status->value }}">{{ $rentalStatusLabel }}</span></span><strong class="app-venue-activity__title">{{ $bookingCourtLabel }}</strong><span class="app-venue-activity__description">{{ $venue->name }}</span>
                    @if($rentalPayment)<span class="app-event-rental-payment" data-event-rental-payment="{{ $rentalPayment['state'] }}"><span>Оплата</span><strong>{{ $rentalPayment['label'] }}</strong></span>@endif
                </button>
                    @if($rentalReview)
                        <details class="app-event-rental-review" data-rental-review>
                            <summary class="badge" aria-label="История рассмотрения: {{ $rentalStatusLabel }}">{{ $rentalStatusLabel }}<svg aria-hidden="true" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-9v1"/></svg></summary>
                            <div class="app-event-rental-review__popover" data-rental-review-history>
                                <strong>История рассмотрения</strong>
                                <ol class="app-event-rental-review__timeline">
                                    @foreach($rentalReview as $entry)
                                        <li><span>{{ $entry['label'] }}</span><time datetime="{{ $entry['at']->toIso8601String() }}">{{ $entry['at']->setTimezone($timezone)->format('d.m.Y H:i') }}</time></li>
                                    @endforeach
                                </ol>
                                @if($booking->status->value === 'requested')
                                    <p class="muted">Просмотр самой заявки отдельно не фиксируется.</p>
                                @endif
                            </div>
                        </details>
                    @endif
                </div>
                @if($canDetachRental || ($owner && in_array($booking->status->value, ['requested','held'], true)))
                    <div class="app-event-actions">
                        @if($canDetachRental)<button class="button secondary" type="button" data-rental-detach-open>Отвязать</button>@endif
                        @if($owner && in_array($booking->status->value, ['requested','held'], true))<button class="icon-button" type="button" data-rental-refresh aria-label="Обновить статус аренды"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#refresh"/></svg></button>@endif
                    </div>
                @endif
            @elseif($pendingRental)
                @php
                    $claim = $pendingRental['claim'];
                @endphp
                <div class="app-event-rental-pending" data-rental-pending>
                    <div class="app-event-rental-pending__heading"><strong>Ожидает подтверждения</strong><button type="button" class="icon-button" data-rental-refresh aria-label="Обновить статус аренды"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#refresh"/></svg></button></div>
                    <strong>{{ $venue->name }}</strong>
                    <span>{{ $claim->court?->publicName() }}</span>
                    <span>{{ $claim->starts_at->setTimezone($timezone)->locale('ru')->translatedFormat('j M · H:i') }}–{{ $claim->ends_at->setTimezone($timezone)->format('H:i') }}</span>
                    <p class="muted">Заявка на подтверждение внешней аренды отправлена.</p>
                    <a class="app-event-link" href="{{ $pendingRental['url'] }}">Подробнее</a>
                </div>
            @else
                <p class="muted">Площадка пока не забронирована.</p>
                @if($canStartRental)
                    @if(!app(\App\Modules\Identity\Application\Services\VerifiedContactOperationalPermissionGranter::class)->hasVerifiedContact(auth()->user()))
                        @php
                            $pendingEmail = auth()->user()->canonical()->identityContactsQuery()
                                ->where('type', 'email')->whereNull('verified_at')->latest('id')->first();
                        @endphp
                        <div class="app-event-contact-required" role="status">
                            <p>Для бронирования необходимо иметь подтверждённый контакт</p>
                            <button type="button" class="button primary" data-event-contact-required
                                @if($pendingEmail) data-contact-id="{{ $pendingEmail->id }}" data-contact-value="{{ $pendingEmail->value }}" @endif>
                                {{ $pendingEmail ? 'Продолжить подтверждение' : 'Подтвердить контакт' }}
                            </button>
                        </div>
                    @elseif(($policy || $venue->hasFreeAccess()) && $venue->courts()->published()->exists())
                        <div class="app-event-actions"><button class="button primary" type="button" data-event-rental-open>Выбрать время аренды</button></div>
                    @else
                        <p class="muted">Онлайн-бронирование этого объекта пока недоступно.</p>
                    @endif
                @endif
            @endif
                <p class="notice" role="alert" data-rental-state-error hidden></p>
            </section>
            @if($eventWallCanView)
            <div class="app-event-chat-layout venue-play-dialog--app" data-venue-play-page data-event-native-discussion
                data-venue-play-pane="{{ $event->id }}" data-authenticated="{{ auth()->check() ? '1' : '0' }}"
                data-event-status="{{ $currentParticipant?->confirmation_version === $event->participation_confirmation_version ? $currentParticipant?->status?->value : 'left' }}"
                data-event-organizer="{{ $owner ? '1' : '0' }}"
                data-event-page-url="{{ $shareUrl }}"
                @if($event->visibility === \App\Modules\Event\Domain\Enums\EventVisibilityEnum::PUBLIC && $event->status === EventStatusEnum::PUBLISHED && !$event->hasEnded())
                data-contextual-action-url="{{ route('contextual.event.stage', $event->routeIdentifier()) }}"
                data-contextual-contact-required="{{ !auth()->check() || !app(\App\Modules\Identity\Application\Services\ContextualActionIntents::class)->ready(auth()->user()) ? '1' : '0' }}"
                @endif
                data-event-participation-url="{{ route('events.participation', $event->routeIdentifier()) }}"
                data-event-wall-url="{{ route('events.wall.index', $event->routeIdentifier()) }}"
                data-event-post-url="{{ route('events.wall.store', $event->routeIdentifier()) }}">
                <section class="panel app-venue-block" id="event-participants">
                    @if($effectivePermissions->contains('event.wallet.manage') && $event->is_paid)
    <p><a class="button secondary" href="{{ route('events.participation-invoices.index', $event->routeIdentifier()) }}">Выставить счета</a></p>
@endif
@if(app(\App\Modules\Invitation\Application\Services\EventInvitationLinkHistory::class)->canOpenWorkspace($event, auth()->user()))
    <p><a class="button secondary" href="{{ route('events.participation-invitations.index', $event->routeIdentifier()) }}">{{ $event->isClosed() ? 'История приглашений' : ($canPersonalInvite ? 'Персональные приглашения' : 'Пригласить друга') }}</a></p>
@endif
@if(config('features.invitations.event_attendance') && app(\App\Modules\Invitation\Application\Services\EventAttendanceInvitationService::class)->canIssue($event, auth()->user()))
    <p><a class="button secondary" href="{{ route('events.attendance-invitations.index', $event->routeIdentifier()) }}">Добавить фактических участников</a></p>
@endif
                    @include('components.event-discussion', ['chatEvent'=>$event,'chatCanRespond'=>false,'chatShowRoster'=>true,'chatShowWall'=>false,'primaryButton'=>'button primary','secondaryButton'=>'button secondary'])
                </section>
                @include('theme::pages.events.partials.planned-games')
                <section class="panel app-venue-block" id="event-discussion">
                    <header class="app-venue-block__header"><h2>Обсуждение</h2></header>
                    @include('components.event-discussion', ['chatEvent'=>$event,'chatCanRespond'=>false,'chatShowRoster'=>false,'primaryButton'=>'button primary','secondaryButton'=>'button secondary'])
                </section>
            </div>
            @else
                @include('theme::pages.events.partials.planned-games')
            @endif
            @if($finished)
                @include('theme::pages.events.partials.event-report')
            @endif
            @include('theme::pages.events.partials.event-revision-history')
        </div>
        @if($canEdit || $canPublishTelegram || $canInvite || $interest || $feedbackManager || $owner || $canSetClosure)
        <aside class="app-venue-page__aside panel app-event-aside" id="event-management" aria-labelledby="event-management-title">
                <header class="app-venue-block__header"><h2 id="event-management-title">Управление</h2></header>
                @if($canEdit)<a class="button secondary" href="{{ route('events.edit', $event->routeIdentifier()) }}"><svg aria-hidden="true"><use href="#context-edit"/></svg>Редактировать</a>@endif
                @if($canPublishTelegram)<a class="button secondary" href="{{ route('events.publications.show', $event->routeIdentifier()) }}">Публикации</a>@endif
                @if($feedbackManager)<button class="button secondary" data-event-dialog-open="event-feedback-settings"><svg aria-hidden="true"><use href="#sliders"/></svg>Обсуждение и комментарии</button>@endif
                @if($canInvite)<button type="button" class="button secondary" data-event-dialog-open="event-invite"><svg aria-hidden="true"><use href="#people"/></svg>Пригласить участников</button>@endif
                @if($interest)<a class="button secondary" href="{{ route('events.interests.show', [$event->routeIdentifier(), $interest->id]) }}"><svg aria-hidden="true"><use href="#message"/></svg>Переписка с площадкой</a>@endif
                @if($canSetClosure)<button type="button" class="button secondary" data-event-dialog-open="event-closure">{{ $event->isClosed() ? 'Повторно открыть мероприятие' : 'Закрыть мероприятие' }}</button>@endif
                @if($owner)
                    @if($canSetClosure || $canEdit || $feedbackManager || $canInvite || $interest)<hr class="app-event-aside__separator">@endif
                    <button type="button" class="button danger" data-event-lifecycle-open><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/></svg>Удалить мероприятие</button>
                @endif
        </aside>
        @endif
    </div>


    @include('theme::components.personal-note-mount', ['noteType' => 'event', 'noteId' => $event->id, 'noteTitle' => $event->title, 'noteMode' => 'section'])
</section>
@include('theme::pages.events.partials.event-detail-dialogs')
@if($canSetClosure)@include('theme::pages.events.partials.event-closure-dialog')@endif
@if($eventWallCanView)
    @include('components.event-discussion-delete-dialog', ['isAppTheme' => true])
    @include('components.event-discussion-styles')
@endif
@if($owner)
    @include('theme::pages.events.partials.lifecycle-dialog', ['restoring' => false])
@endif
@include('theme::partials.venue-map-dialog', ['mapVenue' => null, 'mapShowCurrentVenueLink'=>true])
@if($canPrepareRental && ($policy || $venue->hasFreeAccess()) && $venue->courts()->published()->exists() && app(\App\Modules\Identity\Application\Services\VerifiedContactOperationalPermissionGranter::class)->hasVerifiedContact(auth()->user()))
    @include('theme::pages.events.partials.rental-selection-dialog')
@endif
@if($booking)
<dialog class="mskba-modal app-event-dialog" id="event-booking" aria-labelledby="event-booking-title">
    <header class="mskba-modal__header"><h2 id="event-booking-title">{{ $externalRental ? 'Внешняя аренда' : 'Бронирование №'.$booking->id }}</h2><button type="button" class="icon-button" data-event-dialog-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6l-12 12M6 6l12 12"/></svg></button></header>
    <div class="mskba-modal__body mskba-scroll app-event-panel"><p><strong>Бронирование:</strong> <span class="badge">{{ $rentalStatusLabel }}</span></p>
        @if($rentalPayment)
            <p data-event-rental-payment="{{ $rentalPayment['state'] }}"><strong>Оплата:</strong> {{ $rentalPayment['label'] }}</p>
            @if($rentalPayment['due_at'])<p class="muted">Оплатить до {{ $rentalPayment['due_at']->setTimezone($timezone)->format('d.m.Y H:i') }}</p>@endif
        @endif
        <p>{{ $venue->name }} · {{ $bookingCourtLabel }}</p><p>{{ $address }}</p>@unless($externalRental)<p>Организатор аренды: {{ $rentalCreatorName }}</p>@endunless
        <p>{{ $booking->starts_at?->setTimezone($timezone)->format('d.m.Y H:i') }}–{{ $booking->ends_at?->setTimezone($timezone)->format('d.m.Y H:i') }}</p>
        @if($booking->scope)<p>{{ $booking->scope->label() }}</p>@endif
    </div>
    @if($owner && $event->sourceBooking?->public_id)<footer class="mskba-modal__footer"><a class="button secondary" href="{{ route('account.venue-bookings.show', $event->sourceBooking) }}">Перейти к заявке</a></footer>@endif
</dialog>
@endif
@if($canDetachRental)
<dialog class="mskba-modal app-event-dialog" id="event-rental-detach" aria-labelledby="event-rental-detach-title">
    <header class="mskba-modal__header"><h2 id="event-rental-detach-title">Отвязать аренду</h2><button type="button" class="icon-button" data-rental-dialog-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6l-12 12M6 6l12 12"/></svg></button></header>
    <form method="POST" action="{{ route($externalRental ? 'events.booking.detach-external' : 'events.booking.detach', $event->routeIdentifier()) }}" data-rental-detach-form>
        @csrf
        <input type="hidden" name="booking_id" value="{{ $booking->id }}">
        <input type="hidden" name="booking_version" value="{{ $booking->optimistic_version }}">
        <input type="hidden" name="detach_confirmed" value="1">
        <div class="mskba-modal__body mskba-scroll"><p>Отвязка аренды от мероприятия не означает отмену самого бронирования, возврат средств или освобождение слотов.</p><p class="notice" role="alert" data-rental-detach-error hidden></p></div>
        <footer class="mskba-modal__footer"><button class="button primary" type="submit">Отвязать</button></footer>
    </form>
</dialog>
@endif
@if(!$event->starts_at && $owner && $editable)
<dialog class="mskba-modal app-event-dialog" id="event-schedule" aria-labelledby="event-schedule-title">
    <header class="mskba-modal__header"><h2 id="event-schedule-title">Указать желаемую дату</h2><button type="button" class="icon-button" data-event-dialog-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6l-12 12M6 6l12 12"/></svg></button></header>
    <form method="POST" action="{{ route('events.funnel.schedule', $event->routeIdentifier()) }}">@csrf
        <div class="mskba-modal__body mskba-scroll app-event-panel">
            <label class="field-group">Дата и время (МСК)<input name="starts_at" type="datetime-local" min="{{ now($timezone)->format('Y-m-d\TH:i') }}" required></label>
            <label class="field-group">Статус даты и времени<select name="time_confirmed"><option value="0">Дата и время предварительные</option><option value="1">Дата и время подтверждены</option></select></label>
            <label class="field-group">Продолжительность<span class="select-control"><select name="duration_minutes">@foreach(range(30,480,30) as $duration)<option value="{{ $duration }}" @selected($duration === 90)>{{ $duration }} мин.</option>@endforeach</select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span></label>
        </div><footer class="mskba-modal__footer"><button type="submit" class="button primary">Опубликовать и отправить предзаявку</button></footer>
    </form>
</dialog>
@endif
@if($canInvite)
<dialog class="mskba-modal app-event-dialog" id="event-invite" aria-labelledby="event-invite-title">
    <header class="mskba-modal__header"><h2 id="event-invite-title">Пригласить участников</h2><button type="button" class="icon-button" data-event-dialog-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#close"/></svg></button></header>
    <div class="mskba-modal__body mskba-scroll app-event-panel app-event-invite-choices">
        @if($canPersonalInvite)
            <button type="button" class="button secondary full" data-event-dialog-next="event-invite-user">Пригласить пользователя MSKBA</button>
            <button type="button" class="button secondary full" data-event-dialog-next="event-invite-link">Приглашение по ссылке</button>
            <a class="button secondary full" href="{{ route('events.participation-invitations.index', $event->routeIdentifier()) }}">Отправленные приглашения</a>
        @else
            <p>Персональные приглашения недоступны для этого мероприятия или текущих полномочий.</p>
            <button type="button" class="button secondary full" data-event-dialog-next="event-invite-user">Добавить в список «Подумаю»</button>
        @endif
    </div>
    <footer class="mskba-modal__footer"><button type="button" class="button secondary" data-event-dialog-close>Закрыть</button></footer>
</dialog>
<dialog class="mskba-modal app-event-dialog" id="event-invite-user" aria-labelledby="event-invite-user-title">
    <header class="mskba-modal__header"><h2 id="event-invite-user-title">{{ $canPersonalInvite ? 'Персональное приглашение' : 'Добавить в список «Подумаю»' }}</h2><button type="button" class="icon-button" data-event-dialog-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#close"/></svg></button></header>
    <form method="POST" action="{{ $canPersonalInvite ? route('events.participation-invitations.store', $event->routeIdentifier()) : route('events.participants.manage.store', $event->routeIdentifier()) }}" @if($canPersonalInvite) data-personal-event-invite @endif>@csrf
        <div class="mskba-modal__body mskba-scroll app-event-panel app-event-invitation-picker">
            <div class="field-group" data-entity-predictive-search data-minimum-length="2" data-required="1"
                data-search-url="{{ $canPersonalInvite ? route('events.participation-invitations.index', $event->routeIdentifier()) : route('events.participants.candidates', $event->routeIdentifier()) }}"
                data-search-param="query" data-results-key="{{ $canPersonalInvite ? 'candidates' : 'users' }}">
                <label for="event-invite-user-search">Найти пользователя</label>
                <div class="predictive-search__input-wrap">
                    <input id="event-invite-user-search" class="predictive-search__input" type="search" placeholder="Имя или логин" autocomplete="off" maxlength="100" data-entity-predictive-input role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="event-invite-user-results">
                    <button class="predictive-search__control" type="button" data-entity-predictive-clear hidden aria-label="Очистить"></button>
                    <div class="predictive-search__list d-none mskba-scroll" role="listbox" id="event-invite-user-results" data-entity-predictive-results></div>
                </div>
                <input type="hidden" name="user_id" data-entity-predictive-value>
                <div class="account-privacy__selected" data-entity-predictive-chip hidden><span class="account-privacy__chip"><span data-entity-predictive-chip-label></span><button type="button" aria-label="Снять выбор">×</button></span></div>
                <p class="predictive-search__message muted" data-entity-predictive-message role="status">Введите не менее двух символов.</p>
            </div>
            @if($canPersonalInvite)
                <label class="field-group">Срок действия, дней<input type="number" name="days" value="7" min="1" max="30" required></label>
                <p class="muted">Участник получит приглашение в личном кабинете. Место не резервируется до принятия.</p>
            @else
                <p class="muted">Это прежний способ добавления потенциального участника, а не персональное приглашение.</p>
            @endif
        </div>
        <footer class="mskba-modal__footer"><button type="button" class="button secondary" data-event-dialog-next="event-invite">Назад</button><button type="submit" class="button primary" data-entity-predictive-submit disabled>{{ $canPersonalInvite ? 'Отправить приглашение' : 'Добавить' }}</button></footer>
    </form>
</dialog>
@if($canPersonalInvite)
<dialog class="mskba-modal app-event-dialog" id="event-invite-link" aria-labelledby="event-invite-link-title">
    <header class="mskba-modal__header"><h2 id="event-invite-link-title">Приглашение по ссылке</h2><button type="button" class="icon-button" data-event-dialog-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#close"/></svg></button></header>
    <form method="POST" action="{{ route('events.participation-invitations.store', $event->routeIdentifier()) }}" data-invite-link-create>@csrf
        <input type="hidden" name="external" value="1">
        <div class="mskba-modal__body mskba-scroll app-event-panel">
            <div data-invite-link-setup>@include('components.event-invitation-link-fields')</div>
            @include('components.event-invitation-link-result', ['resultWorkspace' => route('events.participation-invitations.index', $event->routeIdentifier())])
            <p class="muted" data-invite-link-error role="alert" hidden></p>
        </div>
        <footer class="mskba-modal__footer"><button type="button" class="button secondary" data-event-dialog-next="event-invite">Назад</button><button type="button" class="button secondary" data-invite-create-another hidden>Создать ещё</button><button type="submit" class="button primary" data-invite-create-submit>Создать ссылку</button></footer>
    </form>
</dialog>
@endif
@endif
@endsection
@push('styles')
<style>
.app-event-page{padding-block:24px 48px;min-width:0}
.app-event-intro{display:flex;flex-direction:column;gap:16px}.app-event-intro .app-venue-intro__actions{margin-top:auto}
.app-event-chat-layout{display:contents}.app-event-chat-layout>.app-venue-block{scroll-margin-top:calc(var(--app-sticky-offset,124px) + var(--app-venue-nav-height,58px) + 15px)}
.app-event-page .app-venue-block{min-width:0;align-items:stretch}.app-event-page .venue-play-dialog__wall{border:0;padding:0}.app-event-page .venue-play-dialog__messages{max-height:420px}
.app-event-page .app-venue-block p{margin:0}.app-event-where .app-venue-intro__address{align-self:flex-start}
.app-event-audience{display:flex;align-items:center;gap:12px}.app-event-audience .app-venue-interest-summary__avatar{position:relative;overflow:visible;border-color:var(--surface)}
.app-event-audience .app-venue-interest-summary__avatar img{border-radius:50%}.app-event-audience .app-venue-interest-summary__avatar svg{width:24px;height:24px}
.app-event-audience .app-venue-interest-summary__avatar::after{content:"";position:absolute;right:0;bottom:0;width:10px;height:10px;border:2px solid var(--surface);border-radius:50%;background:var(--success)}
.app-event-audience .app-venue-interest-summary__avatar[data-status="tentative"]::after{background:var(--warning)}.app-event-audience .app-venue-interest-summary__avatar[data-status="left"]::after{background:var(--danger)}
.app-event-audience-count{color:var(--accent);font-weight:650}.app-event-completed,.app-event-like-tally{display:inline-flex;align-items:center;gap:6px}.app-event-like-tally svg{display:block;width:16px;height:16px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.app-event-rental-card{position:relative;min-width:0;isolation:isolate}.app-event-rental-card>.app-venue-activity{width:100%}
.app-event-rental-pending{display:grid;gap:8px;min-width:0;border:1px solid var(--line);border-radius:12px;padding:12px}
.app-event-rental-pending__heading{display:flex;align-items:center;justify-content:space-between;gap:8px}
.app-event-rental-pending__heading .icon-button{flex:0 0 44px;width:44px;height:44px;min-width:44px;padding:0}
#event-rental [data-rental-refresh][aria-busy=true] svg{animation:event-rental-spin .8s linear infinite}
@keyframes event-rental-spin{to{transform:rotate(360deg)}}
@media(prefers-reduced-motion:reduce){#event-rental [data-rental-refresh][aria-busy=true] svg{animation:none}}
.app-event-rental-review{position:absolute;right:12px;top:12px;z-index:2}.app-event-rental-review[open]{z-index:5}
.app-event-rental-review summary{display:inline-flex;align-items:center;gap:4px;cursor:pointer;min-height:32px;list-style:none}.app-event-rental-review summary::-webkit-details-marker{display:none}
.app-event-rental-review__popover{position:absolute;right:0;top:calc(100% + 6px);width:min(280px,calc(100vw - 64px));padding:14px;background:var(--surface);border:1px solid var(--line);border-radius:12px;box-shadow:0 8px 28px #0002;text-align:left;white-space:normal}
.app-event-rental-review__timeline{list-style:none;margin:10px 0;padding:0;display:grid;gap:10px}.app-event-rental-review__timeline li{display:grid;gap:3px;font-size:13px}.app-event-rental-review__timeline time,.app-event-rental-review__popover p{font-size:12px;color:var(--muted)}
.app-event-aside .app-venue-activity__title{font-size:14px}.app-event-aside{min-width:0}.app-event-page__columns--single{grid-template-columns:minmax(0,1fr)!important}.app-event-aside h2{margin:0;font-size:20px;line-height:26px}
.app-event-gallery-placeholder{flex:1;align-self:stretch;width:100%;height:auto}
.app-event-aside>.button{display:flex;align-items:center;justify-content:flex-start;gap:8px;text-align:left;white-space:nowrap;font-size:12px;padding-inline:12px}
.app-event-aside>.button svg{width:18px;height:18px;flex:none;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.app-event-revision{display:grid;gap:6px;min-width:0;overflow-wrap:anywhere}.app-event-revision+.app-event-revision{border-top:1px solid var(--line);padding-top:12px}.app-event-revision time{font-size:13px}
.app-event-aside__separator{width:100%;border:0;border-top:1px solid var(--line);margin:2px 0}
.app-event-report-chat{display:grid;gap:12px;min-width:0}.app-event-report-chat .venue-play-dialog__wall{border-top:0;padding-top:0}.app-event-report-divider{border:0;border-top:1px solid var(--line);margin:0;width:100%}.app-event-report-divider[hidden]{display:none}.app-event-report-chat [data-venue-play-comment-notice]{font-size:75%;line-height:1.5}.app-event-report-chat [data-report-reaction-dialog] .field-group{display:grid;gap:8px}.app-event-report-chat [data-report-reaction-dialog] textarea{width:100%}.app-event-report-chat [data-report-reaction-dialog] form{display:flex;flex-direction:column;min-height:0}
.app-event-report-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,180px),1fr));gap:12px}
.app-event-report-grid button{padding:0;overflow:hidden;aspect-ratio:4/3;border-radius:12px;border:1px solid var(--line);background:var(--surface-raised);position:relative;cursor:pointer}
.app-event-report-grid :is(img,video){width:100%;height:100%;object-fit:cover;display:block}.app-event-report-grid .app-event-video-play{position:absolute;inset:50% auto auto 50%;transform:translate(-50%,-50%);color:#fff;background:#18212bcc;padding:12px;border-radius:50%}
.app-event-report-reactions button{display:inline-flex;gap:7px;align-items:center}.app-event-report-reactions svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:1.7;stroke-linecap:round;stroke-linejoin:round}
.app-event-report-reactions button[aria-pressed="true"]{color:var(--accent);border-color:var(--accent);background:var(--surface-raised)}
.app-event-media-viewer{width:min(800px,calc(100vw - 24px))}.app-event-media-viewer :is(img,video){display:block;max-width:100%;max-height:65dvh;margin:auto}
.app-event-dialog .app-event-choice-row{display:flex;justify-content:space-around;gap:12px;flex-wrap:wrap}.app-event-dialog .app-event-choice-row .button{min-width:125px;margin:0}
.app-event-dialog>.mskba-modal__header{display:grid;grid-template-columns:16px minmax(0,1fr) 44px;align-items:center;gap:12px;padding:20px 22px;border-bottom:1px solid var(--line)}
.app-event-dialog>.mskba-modal__header h2{margin:0;font-size:clamp(19px,2vw,25px);grid-column:2}.app-event-dialog>.mskba-modal__header .icon-button{grid-column:3;width:44px;height:44px}
.app-event-dialog .mskba-modal__body{padding:20px 22px}.app-event-dialog .mskba-modal__footer{padding:16px 22px;border-top:1px solid var(--line)}.app-event-page [hidden],.app-event-dialog [hidden]{display:none!important}
.event-feedback-fields{display:grid;gap:12px}.event-feedback-fields label{display:flex;align-items:flex-start;gap:10px}
@media(max-width:900px){.app-event-page .app-event-aside{display:flex;position:static}.app-event-page .app-event-report-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
.app-event-grid{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);gap:20px;align-items:start}
.app-event-column,.app-event-panel{display:grid;gap:16px;min-width:0;align-content:start}
.app-event-panel{padding:24px}
.app-event-panel :is(h2,h3,p),.app-event-page h1{margin:0;overflow-wrap:anywhere}
.app-event-panel h2,.app-event-page .event-social-wall__header h2{font-size:20px;line-height:26px;font-weight:700;letter-spacing:-.015em}.app-event-panel h3{font-size:16px;line-height:24px;font-weight:700}
.app-event-photo{width:100%;max-height:300px;object-fit:cover;border-radius:12px}
.app-event-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.app-event-link{color:var(--accent);text-decoration:underline;text-underline-offset:3px;background:none;border:0;padding:0;cursor:pointer;text-align:left;justify-self:start;min-height:44px;display:inline-flex;align-items:center}
.app-event-booking{display:grid;grid-template-columns:minmax(0,1fr) 20px;gap:8px;padding:16px;min-height:44px;border:1px solid var(--control-line);border-radius:12px;background:var(--surface);color:inherit;text-align:left;cursor:pointer}.app-event-booking:hover{background:var(--surface-raised);border-color:var(--muted)}.app-event-booking strong{grid-column:1;font-size:14px}.app-event-booking__arrow{grid-column:2;grid-row:1/3;align-self:center;width:20px;height:20px;color:var(--muted)}
.app-event-person{display:flex;gap:12px;align-items:center}
.app-event-person img,.app-event-initials{width:44px;height:44px;flex:none;border-radius:50%;object-fit:cover}
.app-event-initials{display:grid;place-items:center;border:1px solid var(--control-line)}
.app-event-person p{font-size:.9rem;margin-top:4px}.app-event-person .badge{margin-inline-start:6px}
.app-event-dot{color:var(--warning)}
.app-event-dot[data-response="confirmed"]{color:var(--success)}.app-event-dot[data-response="left"]{color:var(--danger)}
.app-event-contact-required{display:grid;gap:12px;border:1px solid color-mix(in srgb,var(--danger) 45%,var(--line));border-radius:12px;padding:16px;margin-bottom:8px}.app-event-contact-required .button{justify-self:start}
.app-event-rental-payment{display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:4px 12px;font-size:14px;line-height:20px;grid-column:1/-1;border-top:1px solid var(--line);padding-top:8px;margin-top:4px}
.app-event-rental-payment>span{color:var(--muted)}.app-event-rental-payment>strong{font-weight:600}
.app-event-description{white-space:pre-wrap}
html:has(.app-event-dialog[open]){overflow:hidden}
.app-event-dialog>form{display:flex;flex-direction:column;flex:1 1 auto;min-width:0;min-height:0;overflow:hidden}
.app-event-dialog .mskba-modal__body{display:block}.app-event-dialog .mskba-modal__body>*+*{margin-top:16px}
.app-event-dialog .field-group{display:grid;gap:8px}.app-event-dialog .mskba-modal__footer{display:flex;justify-content:flex-end;gap:12px}
.app-event-page .event-social-wall{display:grid;gap:16px;padding:24px}
.app-event-page .event-social-wall__header h2,.app-event-page .event-social-wall__entry p{margin:0}
.app-event-page .event-social-wall__stats,.app-event-page .event-social-wall__tabs,.app-event-page .event-social-wall__form-actions,.app-event-page .event-social-wall__entry-head{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between}
.app-event-page .event-social-wall__list{display:grid;gap:12px;list-style:none;padding:0;max-height:420px;overflow:auto}
.app-event-page .event-social-wall__entry{display:grid;gap:6px;padding:12px;border:1px solid var(--line);border-radius:12px;overflow-wrap:anywhere}
.app-event-page .event-social-wall__entry.is-system,.app-event-page .event-social-wall__muted{font-size:14px;line-height:20px;color:var(--muted)}
.app-event-page .event-social-wall__tabs{justify-content:flex-start}.app-event-page .event-social-wall__tab.is-active{color:var(--accent);border-color:var(--accent)}
.app-event-page .event-social-wall__form{display:grid;gap:8px}.app-event-page .event-social-wall__form textarea{width:100%}
.app-event-page .event-social-wall__delete{color:var(--accent);background:none;border:0;text-align:left;cursor:pointer;min-height:44px;justify-self:start}
.app-event-page .is-struck{text-decoration:line-through}
@media(max-width:767px){.app-event-grid{grid-template-columns:1fr;gap:16px}.app-event-page{gap:16px}.app-event-panel,.app-event-page .event-social-wall{padding:20px}.app-event-actions form{flex:1}.app-event-actions form button{width:100%}}
</style>
@endpush
@push('scripts')
<script type="module">
const requiredContact=document.querySelector('[data-event-contact-required]');
if(requiredContact){
    let changed=false;
    const contactModal=document.querySelector('[data-contact-add-modal]');
    requiredContact.addEventListener('click',()=>{
        if(!contactModal){location.reload();return;}
        window.dispatchEvent(new CustomEvent('mskba:contact:add',{detail:{
            requireVerified:true,
            resume:requiredContact.dataset.contactId ? {id:Number(requiredContact.dataset.contactId),value:requiredContact.dataset.contactValue} : null
        }}));
    });
    window.addEventListener('mskba:contact:pending',event=>{changed=true;if(event.detail?.id){requiredContact.dataset.contactId=event.detail.id;requiredContact.dataset.contactValue=event.detail.value;}requiredContact.textContent='Продолжить подтверждение';});
    contactModal?.addEventListener('close',()=>{
        if(contactModal.returnValue==='verified'){
            const url=new URL(location.href);
            url.searchParams.set('rental','1');
            location.assign(url);
        }else if(changed || contactModal.dataset.contactVerified==='true')location.reload();
    });
}
const rentalCalendar=document.querySelector('[data-event-rental-calendar]');
if(rentalCalendar){
    function beginRental(){
        rentalCalendar.dispatchEvent(new CustomEvent('mskba:choose-court',{detail:{
            courtId:Number(rentalCalendar.dataset.eventCalendarCourt||rentalCalendar.dataset.courtId),date:rentalCalendar.dataset.originalDate,
            initialTime:rentalCalendar.dataset.originalTime,viewMode:'full'
        }}));
    }
    document.addEventListener('click',event=>{if(event.target.closest('[data-event-rental-open]'))beginRental();});
    const url=new URL(location.href);
    if(document.querySelector('[data-event-rental-open]')&&(url.searchParams.get('rental')==='1'||rentalCalendar.dataset.retryMessage)){
        url.searchParams.delete('rental');history.replaceState(history.state,'',url);
        if(document.readyState==='complete')beginRental();
        else window.addEventListener('load',beginRental,{once:true});
    }
}
// A fresh server-rendered rental block preserves the same permissions,
 // status labels and detail markup after a mutation or a read-only refresh.
let rentalBusy=false;
function rentalStateError(message){
    const error=document.querySelector('[data-rental-state-error]');
    if(error){error.textContent=message;error.hidden=!message;}
}
async function refreshRentalBlock(){
    const block=document.getElementById('event-rental');
    const response=await fetch(block.dataset.rentalRefreshUrl,{credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html'}});
    if(!response.ok)throw Error('Не удалось обновить состояние аренды.');
    const doc=new DOMParser().parseFromString(await response.text(),'text/html');
    const next=doc.getElementById('event-rental');
    if(!next||next.dataset.rentalRefreshUrl!==block.dataset.rentalRefreshUrl)throw Error('Не удалось получить состояние аренды.');
    for(const id of ['event-booking','event-rental-detach']){
        const current=document.getElementById(id),replacement=doc.getElementById(id);
        if(current?.open)current.close();
        current?.remove();
        if(replacement)document.querySelector('[data-native-event-page]').after(document.importNode(replacement,true));
    }
    block.replaceWith(document.importNode(next,true));
    const updatedCalendar=doc.querySelector('[data-event-rental-calendar]');
    if(rentalCalendar&&updatedCalendar){
        for(const key of ['originalDate','originalTime','originalEnd','originalCourt','originalScope','eventCalendarCourt','courtId','courtName'])rentalCalendar.dataset[key]=updatedCalendar.dataset[key]||'';
        const expected=rentalCalendar.querySelector('[name="expected_version"]'), fresh=updatedCalendar.querySelector('[name="expected_version"]');
        if(expected&&fresh)expected.value=fresh.value;
    }
    const currentDate=document.querySelector('[data-event-date-row]'),freshDate=doc.querySelector('[data-event-date-row]');
    if(currentDate&&freshDate)currentDate.replaceWith(document.importNode(freshDate,true));
    const currentCourt=document.querySelector('[data-event-rental-court-label]'),freshCourt=doc.querySelector('[data-event-rental-court-label]');
    if(currentCourt&&freshCourt)currentCourt.textContent=freshCourt.textContent;
}
document.addEventListener('click',async event=>{
    const detach=event.target.closest('[data-rental-detach-open]');
    const refresh=event.target.closest('[data-rental-refresh]');
    if(detach&&!rentalBusy)document.getElementById('event-rental-detach')?.showModal();
    if(!refresh||rentalBusy)return;
    rentalBusy=true;refresh.disabled=true;refresh.setAttribute('aria-busy','true');rentalStateError('');
    try{await refreshRentalBlock();}catch(error){rentalStateError(error.message);}
    finally{rentalBusy=false;refresh.disabled=false;refresh.removeAttribute('aria-busy');}
});
document.addEventListener('submit',async event=>{
    const form=event.target.closest('[data-rental-detach-form]');
    if(!form)return;
    event.preventDefault();
    if(rentalBusy)return;
    rentalBusy=true;
    const dialog=form.closest('dialog'),button=form.querySelector('button[type="submit"]'),close=dialog.querySelector('[data-rental-dialog-close]'),error=form.querySelector('[data-rental-detach-error]');
    const preventCancel=e=>e.preventDefault();
    button.disabled=true;close.disabled=true;button.setAttribute('aria-busy','true');button.textContent='Отвязываем…';error.hidden=true;
    dialog.addEventListener('cancel',preventCancel);
    let detached=false;
    try{
        const result=await fetch(form.action,{method:'POST',body:new FormData(form),credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
        const data=await result.json().catch(()=>({}));
        if(!result.ok||data.booking_id!==null)throw Error(data.message||'Не удалось отвязать аренду.');
        detached=true;dialog.close();await refreshRentalBlock();
    }catch(e){
        if(detached){
            const block=document.getElementById('event-rental');
            block.querySelector('.app-event-rental-card')?.remove();
            block.querySelector('.app-event-actions')?.remove();
            const retry=document.createElement('button');retry.type='button';retry.className='button secondary';retry.dataset.rentalRefresh='';retry.textContent='Обновить';
            block.append(retry);rentalStateError('Аренда отвязана. Не удалось обновить блок. Нажмите «Обновить».');
        }else{error.textContent=e.message;error.hidden=false;}
    }finally{
        rentalBusy=false;button.disabled=false;close.disabled=false;button.removeAttribute('aria-busy');button.textContent='Отвязать';dialog.removeEventListener('cancel',preventCancel);
    }
});
document.addEventListener('click',event=>{document.querySelectorAll('[data-rental-review][open]').forEach(review=>{if(!review.contains(event.target))review.open=false;});});
document.addEventListener('keydown',event=>{const review=event.target.closest('[data-rental-review][open]');if(event.key==='Escape'&&review){event.preventDefault();review.open=false;review.querySelector('summary').focus();}});
document.addEventListener('click',event=>{const button=event.target.closest('[data-event-dialog-open]');if(button)document.getElementById(button.dataset.eventDialogOpen)?.showModal();});
document.addEventListener('click',event=>{const button=event.target.closest('[data-event-dialog-close],[data-rental-dialog-close]');if(button&&!button.disabled)button.closest('dialog')?.close();});
document.querySelectorAll('.app-event-dialog:not([data-report-reaction-dialog])').forEach(dialog=>{let outside=false;const onBackdrop=e=>{const rect=dialog.getBoundingClientRect();return e.target===dialog&&(e.clientX<rect.left||e.clientX>rect.right||e.clientY<rect.top||e.clientY>rect.bottom);};dialog.addEventListener('pointerdown',e=>outside=onBackdrop(e));dialog.addEventListener('pointerup',e=>{if(outside&&onBackdrop(e)&&!dialog.querySelector('[data-rental-detach-form] button[aria-busy=true]'))dialog.close();outside=false;});dialog.addEventListener('pointercancel',()=>outside=false);});
document.querySelectorAll('[data-event-dialog-next]').forEach(b=>b.addEventListener('click',()=>{b.closest('dialog')?.close();document.getElementById(b.dataset.eventDialogNext)?.showModal();}));
document.querySelector('[data-event-copy]')?.addEventListener('click',async e=>{try{await navigator.clipboard.writeText(e.currentTarget.dataset.eventCopy);e.currentTarget.textContent='Ссылка скопирована';}catch{e.currentTarget.textContent='Не удалось скопировать';}});
document.querySelector('#event-report-editor form')?.addEventListener('submit',event=>{
    const form=event.currentTarget,files=[...form.querySelectorAll('input[type="file"]')].flatMap(input=>[...input.files]);
    const warning=form.querySelector('[data-report-upload-error]');
    const invalid=files.some(f=>f.size>10*1024*1024)||files.reduce((n,f)=>n+f.size,0)>18*1024*1024;
    warning.hidden=!invalid;warning.textContent=invalid?'До 10 МБ на файл, до 18 МБ за одну загрузку.':'';
    if(invalid)event.preventDefault();
});
document.querySelectorAll('[data-event-media-open]').forEach(b=>b.addEventListener('click',()=>{
    const viewer=document.getElementById('event-media-viewer'),body=viewer.querySelector('[data-event-media-body]');
    const media=document.createElement(b.dataset.mediaKind==='video'?'video':'img');media.src=b.dataset.eventMediaOpen;
    if(media.tagName==='VIDEO'){media.controls=true;media.playsInline=true;}else media.alt='Фото мероприятия';
    body.replaceChildren(media);viewer.showModal();
}));
document.getElementById('event-media-viewer')?.addEventListener('close',e=>e.currentTarget.querySelector('[data-event-media-body]').replaceChildren());
</script>
@endpush
