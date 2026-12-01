<?php

namespace App\Modules\Event\Application\UseCases;

use App\Modules\Event\Application\Services\EventGamePlanningService;
use App\Modules\Event\Application\Services\StandaloneGameFormationService;
use App\Modules\Event\Application\Services\StandaloneGameInitialSelectionService;
use App\Modules\Event\Application\Services\VenueEventAvailability;
use App\Modules\Event\Domain\Enums\EventParticipantRoleEnum;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Enums\GameFormatEnum;
use App\Modules\Event\Domain\Enums\GameRecruitmentModeEnum;
use App\Modules\Event\Domain\Enums\GameScoringTypeEnum;
use App\Modules\Event\Domain\Enums\GameTimingModeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\UseCases\UpdateUserParticipationRolesHandler;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleEnum;
use App\Modules\Social\Application\Services\SocialWallService;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Support\Text\CyrillicTransliterator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CreateEventHandler
{
    public function __construct(
        private readonly VenueEventAvailability $availability,
        private readonly CyrillicTransliterator $transliterator,
        private readonly StandaloneGameFormationService $standaloneGames,
        private readonly StandaloneGameInitialSelectionService $initialSelections,
        private readonly EventGamePlanningService $gamePlanning,
        private readonly UpdateUserParticipationRolesHandler $participationRoles,
        private readonly SocialWallService $wall,
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(Actor $actor, array $data): Event
    {
        if ($actor->user_id === null) {
            throw new InvalidArgumentException('Войдите в аккаунт, чтобы создать мероприятие.');
        }

        if (! empty($data['event_request_id'])) {
            $existing = Event::query()->where('creation_key', $data['event_request_id'])->first();
            if ($existing !== null) {
                if ((bool) $existing->draft_first !== (bool) ($data['draft_first'] ?? false)) {
                    throw new InvalidArgumentException('Идентификатор относится к другому сценарию создания. Откройте существующее мероприятие.');
                }
                if ($existing->organizerActor?->user?->canonical()->id !== $actor->user?->canonical()->id) {
                    throw new InvalidArgumentException('Идентификатор создания уже использован другим организатором.');
                }
                return $existing->load(['venue', 'court', 'booking', 'participants.user']);
            }
        }

        // Other creation workflows keep their legacy semantics unless they opt in
        // to an explicit attendance decision. Filament always supplies this flag.
        $explicitChoice = array_key_exists('organizer_participates', $data);
        $organizerParticipates = $explicitChoice
            ? filter_var($data['organizer_participates'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : true;
        if ($organizerParticipates === null) {
            throw new InvalidArgumentException('Неверно указано участие организатора.');
        }

        $roles = $data['participation_roles'] ?? null;
        if ($explicitChoice && $organizerParticipates && (! is_array($roles) || $roles === [])) {
            throw new InvalidArgumentException('Выберите хотя бы одну роль участия.');
        }
        if ($roles !== null && (! is_array($roles)
            || collect($roles)->contains(fn ($role): bool => ! is_string($role)
                || UserParticipationRoleEnum::tryFrom($role) === null
                || $role === UserParticipationRoleEnum::ORGANIZER->value))) {
            throw new InvalidArgumentException('Выбрана недопустимая роль участия.');
        }
        $roles = $organizerParticipates
            ? array_values(array_unique($roles ?? [UserParticipationRoleEnum::PLAYER->value]))
            : [];

        $draftFirst = (bool) ($data['draft_first'] ?? false);
        $event = DB::transaction(function () use ($actor, $data, $organizerParticipates, $roles, $draftFirst): Event {
            // Единый порядок блокировок для бронирований: сначала venue, затем bookings/event.
            $venue = $draftFirst && empty($data['venue_id']) ? null : Venue::query()->lockForUpdate()->findOrFail($data['venue_id']);
            if ($draftFirst && $venue !== null && ! $venue->isPubliclyVisible()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['venue_id' => 'Выберите доступную площадку.']);
            }
            if ($venue !== null && $venue->courts()->exists() && ! $venue->publishedCourts()->exists()) {
                throw new InvalidArgumentException('На площадке нет доступных игровых зон.');
            }
            // Some verified venues (including the production -> dev fixture)
            // predate VenueCourt and have no court rows. NULL court_id means
            // the entire venue, as supported by the existing schema/availability.
            $funnel = $draftFirst || (bool) ($data['event_first_funnel'] ?? false);
            $court = isset($data['venue_court_id'])
                ? VenueCourt::query()->published()
                    ->where('venue_id', $venue->id)
                    ->whereKey((int) $data['venue_court_id'])
                    ->first()
                : ($funnel ? null : $venue->preferredPublishedCourt());
            if (isset($data['venue_court_id']) && $court === null) {
                throw new InvalidArgumentException('Выбранная игровая зона отсутствует на площадке.');
            }
            if ($draftFirst && $court === null && $venue !== null && $venue->publishedCourts()->count() === 1) {
                $court = $venue->publishedCourts()->first();
            }
            $timezone = $venue?->schedule()->value('timezone') ?: config('app.timezone', 'Europe/Moscow');
            // The event-first funnel may create an unscheduled draft. Other
            // creation flows retain their obligatory date/time requirement.
            $dateOnly = $draftFirst && preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) ($data['starts_at'] ?? ''));
            $draftDate = $dateOnly ? $data['starts_at'] : null;
            if ($draftDate !== null && $draftDate < CarbonImmutable::now($timezone)->toDateString()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['starts_at' => 'Выберите сегодняшнюю или будущую дату.']);
            }
            $localStart = ! $dateOnly && filled($data['starts_at'] ?? null)
                ? CarbonImmutable::parse($data['starts_at'], $timezone)
                : null;
            if ($localStart === null && ! $funnel) {
                throw new InvalidArgumentException('Выберите дату и время мероприятия.');
            }
            if ($draftFirst && $localStart !== null && $localStart->isPast()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['starts_at' => 'Выберите будущее время.']);
            }
            $durationMinutes = (int) ($data['duration_minutes'] ?? 90);
            if ($durationMinutes < 1 || $durationMinutes > 1440) {
                throw new InvalidArgumentException('Мероприятие должно завершиться в течение суток.');
            }

            // Eloquent and SQL bindings format Carbon timestamps without an
            // offset. Convert the venue-local instant to the database session's
            // timezone *before* binding, otherwise a venue using Moscow time
            // with a UTC connection is stored three hours later.
            $databaseTimezone = DB::connection()->getConfig('timezone') ?: config('app.timezone', 'UTC');
            $startsAt = $localStart?->setTimezone($databaseTimezone);
            $endsAt = $localStart?->addMinutes($durationMinutes)->setTimezone($databaseTimezone);

            $bookingScope = VenueBookingScopeEnum::from($data['booking_scope'] ?? VenueBookingScopeEnum::WHOLE->value);
            // Preliminary time preferences do not occupy the venue schedule.
            // The manager verifies availability before a real booking is made.
            if (! $funnel && $startsAt !== null) {
                $this->availability->assertAvailable($venue, $startsAt, $endsAt, scope: $bookingScope, court: $court);
            }

            $bookingDeferred = $funnel || (bool) ($data['defer_booking'] ?? false);
            $bookingStatus = $venue?->hasFreeAccess()
                ? VenueBookingStatusEnum::CONFIRMED
                : VenueBookingStatusEnum::PENDING;

            $event = Event::query()->create([
                'venue_id' => $venue?->id,
                'venue_court_id' => $court?->id,
                'draft_first' => $draftFirst,
                'draft_date' => $draftDate,
                'draft_duration_minutes' => $draftFirst ? $durationMinutes : null,
                'organizer_actor_id' => $actor->id,
                'participation_confirmation_version' => 1,
                'creation_key' => $data['event_request_id'] ?? null,
                'booking_deferred' => $bookingDeferred,
                'planned_booking_scope' => $bookingScope,
                'title' => $data['title'],
                'alias' => Str::slug($this->transliterator->transliterate($data['title'])),
                'type' => EventTypeEnum::from($data['type']),
                'status' => $draftFirst || $startsAt === null ? EventStatusEnum::DRAFT
                    : ($bookingDeferred || $bookingStatus === VenueBookingStatusEnum::CONFIRMED
                        ? EventStatusEnum::PUBLISHED : EventStatusEnum::DRAFT),
                'visibility' => $draftFirst ? EventVisibilityEnum::PRIVATE : EventVisibilityEnum::from($data['visibility']),
                'draft_visibility' => $draftFirst ? EventVisibilityEnum::from($data['visibility']) : null,
                'description' => $data['description'] ?? null,
                'discussion_enabled' => (bool) ($data['discussion_enabled'] ?? true),
                'report_comments_enabled' => (bool) ($data['report_comments_enabled'] ?? true),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'proposed_time_options' => $draftFirst ? ($localStart === null ? [] : [['starts_at' => $localStart->format('Y-m-d\TH:i'), 'duration_minutes' => $durationMinutes]]) : ($funnel ? ($data['proposed_time_options'] ?? []) : null),
                'max_participants' => $data['max_participants'] ?? null,
                ...app(\App\Modules\Event\Application\Services\EventParticipationPricing::class)->attributes($actor, $data),
                ...app(\App\Modules\Event\Application\Services\EventTimeComment::class)->attributes($actor, $data),
                'time_confirmed' => $startsAt !== null && filter_var($data['time_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ]);

            if (! $bookingDeferred) {
                $event->booking()->create([
                    'venue_id' => $venue->id,
                    'venue_court_id' => $court?->id,
                    'created_by_actor_id' => $actor->id,
                    'status' => $bookingStatus,
                    'scope' => $bookingScope,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                ]);
            }

            $event->participants()->create([
                'user_id' => $actor->user_id,
                'role' => EventParticipantRoleEnum::ORGANIZER,
                'participation_roles' => $roles,
                'status' => $organizerParticipates
                    ? EventParticipantStatusEnum::CONFIRMED
                    : EventParticipantStatusEnum::LEFT,
                'joined_at' => $organizerParticipates ? now() : null,
                'left_at' => $organizerParticipates ? null : now(),
                'confirmation_version' => $event->participation_confirmation_version,
            ]);

            if ($organizerParticipates && ! $draftFirst) {
                $this->wall->appendSystem('event', $event->id, $actor->user, 'event_rsvp_changed', [
                    'from' => null,
                    'to' => EventParticipantStatusEnum::CONFIRMED->value,
                    'confirmation_version' => $event->participation_confirmation_version,
                ]);
            }

            // Event remains a valid container even when no Game is created.
            // Legacy creation routes retain their previous automatic-game behavior;
            // the event-first wizard explicitly controls this optional child.
            $createGame = ! $funnel || (bool) ($data['create_game'] ?? true);
            if (! $draftFirst && $funnel && array_key_exists('games', $data)) {
                $this->gamePlanning->initialize($event, $actor, $data['games']);
            } elseif (! $draftFirst && $event->type === EventTypeEnum::GAME && $createGame) {
                $game = $this->standaloneGames->initialize(
                    $event,
                    $actor,
                    null,
                    null,
                    (int) ($data['side_a_size'] ?? 5),
                    (int) ($data['side_b_size'] ?? 5),
                    GameScoringTypeEnum::from($data['scoring_type'] ?? GameScoringTypeEnum::STREETBALL->value),
                    GameFormatEnum::from($data['game_format'] ?? GameFormatEnum::STREETBALL_3X3->value),
                    GameTimingModeEnum::from($data['timing_mode'] ?? GameTimingModeEnum::WHOLE_GAME->value),
                    isset($data['periods_count']) ? (int) $data['periods_count'] : null,
                    GameRecruitmentModeEnum::from(
                        $data['game_recruitment_mode'] ?? GameRecruitmentModeEnum::PREFORMED_TEAMS->value,
                    ),
                    (bool) ($data['game_accepts_applications'] ?? true),
                );

                $this->initialSelections->apply(
                    $game,
                    $actor,
                    isset($data['team_a_id']) ? (int) $data['team_a_id'] : null,
                    isset($data['team_b_id']) ? (int) $data['team_b_id'] : null,
                );
            }

            // The explicit checkbox is independent of event-scoped organizer rights.
            if (filter_var($data['add_organizer_role'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $user = $actor->user?->canonical();
                if ($user !== null && ! $user->participationRoles()->where('role', UserParticipationRoleEnum::ORGANIZER->value)->exists()) {
                    $this->participationRoles->updateOne($user, UserParticipationRoleEnum::ORGANIZER, true);
                }
            }

            return $event->load(['venue', 'court', 'booking', 'participants.user']);
        });

        if (! $draftFirst) {
            event(new EventChanged($event->id));
        }

        return $event;
    }
}
