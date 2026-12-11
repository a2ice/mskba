<?php

namespace App\Modules\Event\Application\UseCases;

use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Application\Services\EventVenueInterestService;
use App\Modules\Event\Application\Services\VenueEventAvailability;
use App\Modules\Event\Domain\Enums\EventParticipantRoleEnum;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\EventResponsibilityPermission;
use App\Modules\Event\Domain\Models\VenueBooking;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Application\Services\BackofficePermissionManager;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Support\Text\CyrillicTransliterator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class UpdateEventHandler
{
    public function __construct(
        private readonly EventManagementAccess $access,
        private readonly VenueEventAvailability $availability,
        private readonly CyrillicTransliterator $transliterator,
    ) {}

    /**
     * @param array{
     *     venue_id?: int,
     *     venue_court_id?: int|null,
     *     booking_scope?: string|null,
     *     title: string,
     *     type: string,
     *     visibility: string,
     *     description?: string|null,
     *     starts_at?: string,
     *     duration_minutes?: int,
     *     max_participants?: int|null
     * } $data
     */
    public function handle(string $identifier, Actor $actor, array $data, bool $asBackoffice = false): Event
    {
        $reference = Event::query()->whereRouteIdentifier($identifier)->firstOrFail(['id', 'venue_id', 'venue_court_id']);
        $requestedVenueId = (int) ($data['venue_id'] ?? $reference->venue_id);
        $venueIds = collect([$reference->venue_id, $requestedVenueId])->unique()->sort()->values();

        $event = DB::transaction(function () use ($reference, $requestedVenueId, $venueIds, $actor, $data, $asBackoffice): Event {
            // Общий порядок для бронирований: venue(s) по id -> event -> booking.
            $venues = Venue::query()
                ->whereKey($venueIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $event = Event::query()->whereKey($reference->id)->lockForUpdate()->firstOrFail();

            if ($event->venue_id !== $reference->venue_id || $event->venue_court_id !== $reference->venue_court_id) {
                throw new InvalidArgumentException('Мероприятие уже было перенесено. Обновите страницу и повторите действие.');
            }

            if (! $asBackoffice) {
                $this->access->assertAllows($event, $actor, EventResponsibilityPermissionEnum::UPDATE_EVENT);
            } else {
                $this->assertBackofficeEventManage($actor);
            }
            if (filter_var($data['publish_to_telegram'] ?? false, FILTER_VALIDATE_BOOLEAN)
                || ($data['telegram_chat_ids'] ?? []) !== [] || array_filter($data['telegram_publication_actions'] ?? []) !== []) {
                $this->access->assertAllows($event, $actor, EventResponsibilityPermissionEnum::MANAGE_TELEGRAM_PUBLICATIONS);
            }
            if ($event->trainingSession()->exists()) {
                throw new InvalidArgumentException('Связанное с секцией мероприятие редактируется через занятие.');
            }
            $requestedType = EventTypeEnum::from($data['type']);

            if ($requestedType !== $event->type
                && ($requestedType === EventTypeEnum::GAME || $event->type === EventTypeEnum::GAME)) {
                throw new InvalidArgumentException(
                    'Тип «Игра» нельзя назначить или изменить через обычное редактирование мероприятия.'
                );
            }

            if ($event->isClosed() || in_array($event->status, [EventStatusEnum::CANCELLED, EventStatusEnum::COMPLETED], true)
                || $event->ends_at?->lessThanOrEqualTo(now())) {
                throw new InvalidArgumentException('Завершённое или отменённое мероприятие нельзя редактировать.');
            }

            if ($event->starts_at === null && $event->booking_deferred && $event->status === EventStatusEnum::DRAFT) {
                if (array_intersect(['venue_id', 'venue_court_id', 'starts_at', 'duration_minutes', 'booking_scope'], array_keys($data)) !== []) {
                    throw new InvalidArgumentException('Дату и время черновика задайте на странице мероприятия.');
                }
                $maxParticipants = isset($data['max_participants']) ? (int) $data['max_participants'] : null;
                if ($maxParticipants !== null && $maxParticipants < app(\App\Modules\Event\Application\Services\EventIdentityParticipationService::class)->confirmedIdentityCount($event)) {
                    throw new InvalidArgumentException('Лимит участников не может быть меньше числа уже записавшихся.');
                }
                $event->forceFill([
                    'title' => $data['title'],
                    'alias' => Str::slug($this->transliterator->transliterate($data['title'])),
                    'type' => $requestedType,
                    'visibility' => EventVisibilityEnum::from($data['visibility']),
                    'description' => $data['description'] ?? null,
                ...($event->canManageFeedback($actor->user) ? array_intersect_key($data, array_flip(['discussion_enabled', 'report_comments_enabled', 'participant_invitation_policy'])) : []),
                    'max_participants' => $maxParticipants,
                ...app(\App\Modules\Event\Application\Services\EventParticipationPricing::class)->attributes($actor, $data, $event),
                ...app(\App\Modules\Event\Application\Services\EventTimeComment::class)->attributes($actor, $data, $event),
                    'time_confirmed' => false,
                ])->save();

                if (filter_var($data['publish_to_telegram'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    app(\App\Modules\Telegram\Application\UseCases\PrepareTelegramEventPublicationsHandler::class)
                        ->handle($event, $data['telegram_chat_ids'] ?? [], $data['telegram_publication_mode'] ?? 'card');
                }

                return $event->refresh()->load(['venue.schedule', 'court', 'booking']);
            }

            $booking = VenueBooking::query()
                ->where('event_id', $event->id)
                ->lockForUpdate()
                ->first();
            if ($booking === null && ! $event->booking_deferred) {
                throw new InvalidArgumentException('Бронирование мероприятия не найдено.');
            }
            $eventTimeOnly = filter_var($data['event_time_only'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($eventTimeOnly && ($requestedVenueId !== $event->venue_id
                || array_key_exists('venue_court_id', $data) || array_key_exists('booking_scope', $data))) {
                throw new InvalidArgumentException('Измените только дату и время мероприятия; параметры аренды остаются прежними.');
            }
            $currentVenue = $venues->get($event->venue_id);
            $targetVenue = $venues->get($requestedVenueId);

            if (! $currentVenue instanceof Venue || ! $targetVenue instanceof Venue) {
                throw new InvalidArgumentException('Выбранная площадка недоступна.');
            }

            $requestedCourtId = array_key_exists('venue_court_id', $data)
                ? ($data['venue_court_id'] === null ? null : (int) $data['venue_court_id'])
                : ($targetVenue->id === $event->venue_id ? $event->venue_court_id : null);
            $targetCourt = $requestedCourtId !== null
                ? VenueCourt::query()
                    ->where('venue_id', $targetVenue->id)
                    ->whereKey($requestedCourtId)
                    ->first()
                : ($event->proposed_time_options !== null ? null : ($targetVenue->primaryCourt()->first() ?? $targetVenue->courts()->first()));
            if ($requestedCourtId !== null && $targetCourt === null) {
                throw new InvalidArgumentException('Выбранная игровая зона отсутствует на площадке.');
            }

            $timezone = config('app.timezone');
            $bookingDataProvided = array_key_exists('venue_id', $data)
                || array_key_exists('venue_court_id', $data)
                || array_key_exists('starts_at', $data)
                || array_key_exists('duration_minutes', $data)
                || array_key_exists('booking_scope', $data);
            $localStart = $bookingDataProvided
                ? CarbonImmutable::parse(
                    $data['starts_at'] ?? $event->starts_at->setTimezone($timezone),
                    $timezone,
                )
                : $event->starts_at;
            $durationMinutes = $bookingDataProvided
                ? (int) ($data['duration_minutes'] ?? $event->starts_at->diffInMinutes($event->ends_at))
                : (int) $event->starts_at->diffInMinutes($event->ends_at);

            if ($durationMinutes < 1 || $durationMinutes > 1440) {
                throw new InvalidArgumentException('Мероприятие должно завершиться в течение суток.');
            }

            $currentDuration = (int) $event->starts_at->diffInMinutes($event->ends_at);
            $bookingScope = $eventTimeOnly
                ? ($event->planned_booking_scope ?? VenueBookingScopeEnum::WHOLE)
                : VenueBookingScopeEnum::from($data['booking_scope'] ?? $booking?->scope?->value ?? $event->planned_booking_scope?->value ?? VenueBookingScopeEnum::WHOLE->value);
            $bookingChanged = $bookingDataProvided && (
                $targetVenue->id !== $event->venue_id
                || (! $eventTimeOnly && $targetCourt?->id !== ($booking?->venue_court_id ?? $event->venue_court_id))
                || (! $eventTimeOnly && $bookingScope !== ($booking?->scope ?? $event->planned_booking_scope ?? VenueBookingScopeEnum::WHOLE))
                || intdiv($localStart->getTimestamp(), 60) !== intdiv($event->starts_at->getTimestamp(), 60)
                || $durationMinutes !== $currentDuration
            );
            // SQL timestamp bindings have no explicit offset. Persist wall
            // values in the DB session timezone, not necessarily the venue's
            // timezone (e.g. Moscow venue on a UTC connection).
            $databaseTimezone = DB::connection()->getConfig('timezone') ?: config('app.timezone', 'UTC');
            $startsAt = $bookingChanged ? $localStart->setTimezone($databaseTimezone) : $event->starts_at;
            $endsAt = $bookingChanged
                ? $localStart->addMinutes($durationMinutes)->setTimezone($databaseTimezone)
                : $event->ends_at;

            if ($bookingChanged) {
                if (! $eventTimeOnly && $event->booking_id !== null) {
                    throw new InvalidArgumentException('Время, площадка и зал связанного мероприятия меняются только через перенос брони.');
                }
                if (! $eventTimeOnly && $booking !== null && (! $currentVenue->hasFreeAccess() || ! $targetVenue->hasFreeAccess())) {
                    throw new InvalidArgumentException(
                        'Площадку, зал и время пока можно менять только для мероприятий на свободных площадках.'
                    );
                }

                $minimumStartsAt = CarbonImmutable::now($timezone)->subMinute()->startOfMinute();

                if ($startsAt->lessThan($minimumStartsAt)) {
                    throw new InvalidArgumentException('Начало не может быть раньше текущего времени.');
                }

                if (! $eventTimeOnly && ! ($event->booking_deferred && $booking === null)) {
                    $this->availability->assertAvailable(
                        $targetVenue,
                        $startsAt,
                        $endsAt,
                        $booking?->id,
                        scope: $bookingScope,
                        court: $targetCourt,
                    );
                }
            }

            $maxParticipants = isset($data['max_participants']) ? (int) $data['max_participants'] : null;
            $confirmedParticipants = $event->participants()
                ->where('status', EventParticipantStatusEnum::CONFIRMED->value)
                ->count();

            if ($maxParticipants !== null && $maxParticipants < $confirmedParticipants) {
                throw new InvalidArgumentException('Лимит участников не может быть меньше числа уже записавшихся.');
            }

            // A later explicit time-status edit supersedes a pending rental sync,
            // without changing the participation revision for a status-only edit.
            if ($booking?->event_time_sync_version !== null
                && array_key_exists('time_confirmed', $data)
                && filter_var($data['time_confirmed'], FILTER_VALIDATE_BOOLEAN) !== (bool) $event->time_confirmed) {
                $booking->forceFill(['event_time_sync_version' => null])->save();
            }

            $previousVenue = $event->venue_id;
            $previousCourt = $event->venue_court_id;
            $previousStart = $event->starts_at;
            $previousEnd = $event->ends_at;
            $previousScope = $booking?->scope?->value ?? $event->planned_booking_scope?->value;

            $event->forceFill([
                'title' => $data['title'],
                'alias' => Str::slug($this->transliterator->transliterate($data['title'])),
                'type' => $requestedType,
                'visibility' => EventVisibilityEnum::from($data['visibility']),
                'description' => $data['description'] ?? null,
                ...($event->canManageFeedback($actor->user) ? array_intersect_key($data, array_flip(['discussion_enabled', 'report_comments_enabled', 'participant_invitation_policy'])) : []),
                'max_participants' => $maxParticipants,
                ...app(\App\Modules\Event\Application\Services\EventParticipationPricing::class)->attributes($actor, $data, $event),
                ...app(\App\Modules\Event\Application\Services\EventTimeComment::class)->attributes($actor, $data, $event),
                'venue_id' => $targetVenue->id,
                'venue_court_id' => $bookingDataProvided && ! $eventTimeOnly ? $targetCourt?->id : $event->venue_court_id,
                'planned_booking_scope' => $bookingScope,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'time_confirmed' => array_key_exists('time_confirmed', $data)
                    ? filter_var($data['time_confirmed'], FILTER_VALIDATE_BOOLEAN)
                    : ($bookingChanged ? false : $event->time_confirmed),
                'proposed_time_options' => $bookingChanged && $event->proposed_time_options !== null
                    ? [['starts_at' => $localStart->format('Y-m-d\TH:i'), 'duration_minutes' => $durationMinutes]]
                    : $event->proposed_time_options,
                'participation_confirmation_version' => $bookingChanged
                    ? $event->participation_confirmation_version + 1
                    : $event->participation_confirmation_version,
            ])->save();

            if ($bookingChanged) {
                if ($booking !== null && ! $eventTimeOnly) {
                    $booking->forceFill([
                        'venue_id' => $targetVenue->id,
                        'venue_court_id' => $targetCourt?->id,
                        'status' => VenueBookingStatusEnum::CONFIRMED,
                        'scope' => $bookingScope,
                        'starts_at' => $startsAt,
                        'ends_at' => $endsAt,
                    ])->save();
                    $event->forceFill(['status' => EventStatusEnum::PUBLISHED])->save();
                }
                $event->venueRevisions()->create([
                    'revision' => (int) $event->venueRevisions()->max('revision') + 1,
                    'changed_by_actor_id' => $actor->id,
                    'previous_venue_id' => $previousVenue,
                    'next_venue_id' => $targetVenue->id,
                    'previous_court_id' => $previousCourt,
                    'next_court_id' => $event->venue_court_id,
                    'previous_scope' => $previousScope,
                    'next_scope' => $bookingScope->value,
                    'previous_starts_at' => $previousStart,
                    'previous_ends_at' => $previousEnd,
                    'next_starts_at' => $startsAt,
                    'next_ends_at' => $endsAt,
                    'reason' => trim((string) ($data['revision_reason'] ?? '')) ?: null,
                ]);
                if ($event->booking_deferred && $booking === null) {
                    app(EventVenueInterestService::class)->revise($event, $actor);
                }
                $event->participants()
                    ->where('role', EventParticipantRoleEnum::ORGANIZER->value)
                    ->update(['confirmation_version' => $event->participation_confirmation_version]);
                $participantIds = $event->participants()
                    ->where('role', EventParticipantRoleEnum::PARTICIPANT->value)
                    ->pluck('id');
                EventResponsibilityPermission::query()
                    ->whereIn('event_participant_id', $participantIds)
                    ->delete();
                $event->participants()
                    ->where('role', EventParticipantRoleEnum::PARTICIPANT->value)
                    ->update([
                        'responsibility_status' => null,
                        'responsibility_requested_by_user_id' => null,
                        'responsibility_requested_at' => null,
                        'responsibility_responded_at' => null,
                    ]);
            }

            $publishToTelegram = array_key_exists('publish_to_telegram', $data)
                ? filter_var($data['publish_to_telegram'], FILTER_VALIDATE_BOOLEAN)
                : $event->status === EventStatusEnum::PUBLISHED && ($data['telegram_chat_ids'] ?? []) !== [];
            if ($publishToTelegram) {
                app(\App\Modules\Telegram\Application\UseCases\PrepareTelegramEventPublicationsHandler::class)
                    ->handle($event, $data['telegram_chat_ids'] ?? [], $data['telegram_publication_mode'] ?? 'card');
            }

            app(\App\Modules\Telegram\Application\UseCases\PrepareTelegramEventPublicationsHandler::class)
                ->queueActions($event, $data['telegram_publication_actions'] ?? []);

            return $event->refresh()->load(['venue.schedule', 'court', 'booking']);
        });

        event(new EventChanged($event->id));

        return $event;
    }

    private function assertBackofficeEventManage(Actor $actor): void
    {
        $user = $actor->user?->canonical();
        $permissions = app(BackofficePermissionManager::class);
        abort_unless($user !== null
            && $permissions->allows($user, Permission::BACKOFFICE_ACCESS)
            && $permissions->allows($user, Permission::BACKOFFICE_EVENT_MANAGE), 403);
    }
}
