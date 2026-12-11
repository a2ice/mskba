<?php

namespace App\Modules\Event\Application\Services;

use App\Modules\Event\Domain\Enums\EventParticipantRoleEnum;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Social\Application\Services\SocialWallService;
use App\Modules\Telegram\Application\UseCases\PrepareTelegramEventPublicationsHandler;
use App\Modules\Venue\Domain\Models\Venue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class EventDraftEditor
{
    public function apply(Event $draft, Actor $actor, string $section, array $input): string
    {
        abort_unless($draft->isPreparationDraft(), 409);
        $rules = match ($section) {
            'base' => ['title' => ['required', 'string', 'min:2', 'max:150'],
                'type' => ['required', Rule::in(EventTypeEnum::creatableValues())], 'description' => ['nullable', 'string', 'max:5000']],
            'schedule' => ['venue_id' => ['nullable', 'integer', 'exists:venues,id'],
                'venue_court_id' => ['nullable', 'integer', Rule::exists('venue_courts', 'id')->where('venue_id', (int) ($input['venue_id'] ?? 0))],
                'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i,Y-m-d'],
                'duration_minutes' => ['required', 'integer', 'between:5,1440'], ...EventTimeComment::rules()],
            'participants' => ['max_participants' => ['nullable', 'integer', 'between:2,500'],
                'organizer_participates' => ['required', 'boolean']],
            'pricing' => [...EventParticipationPricing::rules(), 'is_paid' => ['required', 'boolean']],
            'rental' => ['estimated_rental_minor' => ['nullable', 'integer', 'between:0,9999999999'],
                'estimate_venue_id' => ['required_with:estimated_rental_minor', 'nullable', 'integer'],
                'estimate_court_id' => ['required_with:estimated_rental_minor', 'nullable', 'integer'],
                'estimate_starts_at' => ['required_with:estimated_rental_minor', 'nullable', 'date_format:Y-m-d\\TH:i'],
                'estimate_duration_minutes' => ['required_with:estimated_rental_minor', 'nullable', 'integer', 'between:5,1440']],
            'settings' => ['visibility' => ['required', Rule::enum(EventVisibilityEnum::class)],
                'participant_invitation_policy' => ['sometimes', Rule::in(['auto', 'allow', 'deny'])],
                'discussion_enabled' => ['required', 'boolean'], 'report_comments_enabled' => ['required', 'boolean'],
                'publish_to_telegram' => ['sometimes', 'boolean'],
                'telegram_publication_mode' => ['sometimes', Rule::in(['card', 'card_with_poll'])],
                'telegram_chat_ids' => ['required_if:publish_to_telegram,1,true', 'array', 'min:1'],
                'telegram_chat_ids.*' => ['integer', 'distinct', Rule::exists('telegram_chats', 'id')->where('is_active', true)->where('publishes_events', true)]],
            default => abort(404),
        };
        $data = Validator::make($input, $rules, [
            'title.required' => 'Укажите название мероприятия.',
            'title.min' => 'Название должно содержать хотя бы два символа.',
            'starts_at.date_format' => 'Укажите корректные дату и время.',
            'max_participants.between' => 'Укажите от 2 до 500 участников или оставьте поле пустым.',
            'cost_inclusion_custom_title.required_if' => 'Укажите название своего варианта расходов.',
            'total_cost.regex' => 'Укажите корректную общую стоимость мероприятия.',
            'participant_cost.regex' => 'Укажите корректную стоимость участия.',
            'telegram_chat_ids.required_if' => 'Выберите хотя бы один чат для публикации.',
            'telegram_chat_ids.min' => 'Выберите хотя бы один чат для публикации.',
            'venue_court_id.exists' => 'Зал не относится к выбранной площадке.',
            'venue_id.exists' => 'Выберите доступную площадку.',
        ])->validate();
        switch ($section) {
            case 'base':
                $draft->fill($data);
                break;
            case 'schedule':
                $venue = isset($data['venue_id']) ? Venue::query()->findOrFail($data['venue_id']) : null;
                if ($venue !== null && ! $venue->isPubliclyVisible()) {
                    throw ValidationException::withMessages(['venue_id' => 'Выберите доступную площадку.']);
                }
                $court = isset($data['venue_court_id']) ? $venue?->courts()->find($data['venue_court_id']) : null;
                if (isset($data['venue_court_id']) && $court === null) {
                    throw ValidationException::withMessages(['venue_court_id' => 'Зал не относится к выбранной площадке.']);
                }
                if ($venue !== null && $court === null && $venue->courts()->count() === 1) {
                    $court = $venue->courts()->first();
                }
                $tz = config('app.timezone');
                $dateOnly = preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) ($data['starts_at'] ?? ''));
                $draftDate = $dateOnly ? $data['starts_at'] : null;
                if ($draftDate !== null && $draftDate < CarbonImmutable::now($tz)->toDateString()) {
                    throw ValidationException::withMessages(['starts_at' => 'Выберите сегодняшнюю или будущую дату.']);
                }
                $local = ! $dateOnly && isset($data['starts_at']) ? CarbonImmutable::createFromFormat('Y-m-d\TH:i', $data['starts_at'], $tz) : null;
                if ($local?->isPast()) {
                    throw ValidationException::withMessages(['starts_at' => 'Выберите будущее время.']);
                }
                $dbTz = DB::connection()->getConfig('timezone') ?: config('app.timezone', 'UTC');
                $draft->fill([
                    'venue_id' => $venue?->id, 'venue_court_id' => $court?->id,
                    'draft_date' => $draftDate,
                    'draft_duration_minutes' => (int) $data['duration_minutes'],
                    'starts_at' => $local?->setTimezone($dbTz),
                    'ends_at' => $local?->addMinutes((int) $data['duration_minutes'])->setTimezone($dbTz),
                    'proposed_time_options' => $local === null ? [] : [['starts_at' => $local->format('Y-m-d\TH:i'), 'duration_minutes' => (int) $data['duration_minutes']]],
                    ...app(EventTimeComment::class)->attributes($actor, $data, $draft),
                    'time_confirmed' => $local !== null && filter_var($data['time_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ]);
                if ($draft->isDirty(['venue_id', 'venue_court_id', 'starts_at', 'ends_at', 'draft_date'])) {
                    if ($draft->booking_id !== null || $draft->booking()->exists()) {
                        throw ValidationException::withMessages(['starts_at' => 'Сначала отмените или измените связанную заявку на аренду.']);
                    }
                    $draft->participation_confirmation_version++;
                    $draft->draft_rental_estimate = null;
                    $draft->participants()->where('role', EventParticipantRoleEnum::ORGANIZER->value)
                        ->update(['confirmation_version' => $draft->participation_confirmation_version]);
                }
                $draft->unsetRelation('venue')->unsetRelation('court');
                break;
            case 'participants':
                $draft->fill(['max_participants' => $data['max_participants'] ?? null,
                    ...app(EventParticipationPricing::class)->attributes($actor, ['max_participants' => $data['max_participants'] ?? null], $draft)]);
                $participates = filter_var($data['organizer_participates'], FILTER_VALIDATE_BOOLEAN);
                $draft->participants()->where('role', EventParticipantRoleEnum::ORGANIZER->value)->update([
                    'status' => $participates ? EventParticipantStatusEnum::CONFIRMED->value : EventParticipantStatusEnum::LEFT->value,
                    'joined_at' => $participates ? now() : null, 'left_at' => $participates ? null : now(),
                    'participation_roles' => json_encode($participates ? ['player'] : []),
                ]);
                break;
            case 'pricing':
                $draft->fill(app(EventParticipationPricing::class)->attributes($actor, [...$data, 'max_participants' => $draft->max_participants], $draft));
                break;
            case 'rental':
                if (isset($data['estimated_rental_minor'])) {
                    $option = $draft->proposed_time_options[0] ?? null;
                    if ((int) $data['estimate_venue_id'] !== (int) $draft->venue_id
                        || (int) $data['estimate_court_id'] !== (int) $draft->venue_court_id
                        || $data['estimate_starts_at'] !== ($option['starts_at'] ?? null)
                        || (int) $data['estimate_duration_minutes'] !== ($option['duration_minutes'] ?? null)) {
                        throw ValidationException::withMessages(['estimated_rental_minor' => 'Сначала примените выбранное место и время.']);
                    }
                    $draft->draft_rental_estimate = [
                        'minor' => (int) $data['estimated_rental_minor'],
                        'venue_id' => (int) $data['estimate_venue_id'],
                        'court_id' => (int) $data['estimate_court_id'],
                        'starts_at' => $data['estimate_starts_at'],
                        'duration_minutes' => (int) $data['estimate_duration_minutes'],
                    ];
                } else {
                    $draft->draft_rental_estimate = null;
                }
                break;
            case 'settings':
                $ids = filter_var($data['publish_to_telegram'] ?? false, FILTER_VALIDATE_BOOLEAN) ? ($data['telegram_chat_ids'] ?? []) : [];
                if ($ids !== []) {
                    abort_unless(app(EventManagementAccess::class)->allows($draft, $actor, \App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum::MANAGE_TELEGRAM_PUBLICATIONS), 403);
                }
                if ($ids !== [] && $data['visibility'] !== EventVisibilityEnum::PUBLIC->value) {
                    throw ValidationException::withMessages(['publish_to_telegram' => 'Для публикации в соцсетях мероприятие должно быть открытым.']);
                }
                $draft->fill(['draft_visibility' => $data['visibility'], 'discussion_enabled' => $data['discussion_enabled'],
                    'report_comments_enabled' => $data['report_comments_enabled'], 'draft_telegram_chat_ids' => $ids,
                    'draft_telegram_publication_mode' => $data['telegram_publication_mode'] ?? $draft->draft_telegram_publication_mode ?? 'card',
                    'participant_invitation_policy' => $data['participant_invitation_policy'] ?? $draft->participant_invitation_policy ?? 'auto']);
                break;
        }
        $sections = $draft->draft_applied_sections ?? [];
        // Changes to the schedule invalidate the rental confirmation; a new
        // capacity can also recalculate the already applied participant price.
        if ($section === 'schedule' && $draft->isDirty(['venue_id', 'venue_court_id', 'starts_at', 'ends_at', 'draft_date', 'draft_duration_minutes'])) {
            $sections = array_values(array_diff($sections, ['rental']));
        }
        if ($section === 'participants' && $draft->isDirty('participant_cost_minor')) {
            $sections = array_values(array_diff($sections, ['pricing']));
        }
        $draft->forceFill(['draft_applied_sections' => array_values(array_unique([...$sections, $section]))])->save();

        return $this->summary($draft, $section);
    }

    /** Shared section validation for full-page creation and publication. */
    public function applySections(Event $draft, Actor $actor, array $sections): array
    {
        $errors = [];
        foreach (['base', 'schedule', 'participants', 'pricing', 'rental', 'settings'] as $section) {
            if (! array_key_exists($section, $sections)) {
                continue;
            }
            try {
                // A failed section must not leave mutations in the aggregate.
                DB::transaction(fn () => $this->apply($draft, $actor, $section, $sections[$section]));
            } catch (ValidationException $exception) {
                $errors += $exception->errors();
                $draft->refresh();
            }
        }
        return $errors;
    }

    /** Validate the current aggregate without publication or side effects. */
    public function publicationErrors(Event $draft, array $errors = []): array
    {
        if (mb_strlen(trim((string) $draft->title)) < 2 || mb_strlen((string) $draft->title) > 150) {
            $errors['title'] ??= ['Укажите название мероприятия.'];
        }
        if (! in_array($draft->type?->value, EventTypeEnum::creatableValues(), true)) {
            $errors['type'] ??= ['Выберите тип мероприятия.'];
        }
        // Keep the existing published-event contract: scheduled, venue-backed
        // events. The creation dialog and section saves permit missing values.
        if ($draft->venue_id === null || ! $draft->venue?->isPubliclyVisible()) {
            $errors['venue_id'] ??= ['Выберите площадку для публикации.'];
        }
        if ($draft->starts_at === null || $draft->starts_at->isPast()) {
            $errors['starts_at'] ??= ['Укажите будущие дату и время.'];
        }
        if ($draft->is_paid && (! $draft->total_cost_minor || ! $draft->participant_cost_minor)) {
            $errors['total_cost'] ??= ['Укажите стоимость платного мероприятия.'];
        }
        $visibility = $draft->draft_visibility ?? EventVisibilityEnum::PUBLIC;
        if (($draft->draft_telegram_chat_ids ?? []) !== [] && $visibility !== EventVisibilityEnum::PUBLIC) {
            $errors['publish_to_telegram'] ??= ['Для публикации в соцсетях мероприятие должно быть открытым.'];
        }
        if ($draft->venue_court_id !== null && ! $draft->venue?->courts()->whereKey($draft->venue_court_id)->exists()) {
            $errors['venue_court_id'] ??= ['Зал не относится к выбранной площадке.'];
        }
        return $errors;
    }

    public function publish(Event $draft, Actor $actor, array $sections): void
    {
        $errors = $this->publicationErrors($draft, $this->applySections($draft, $actor, $sections));
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $visibility = $draft->draft_visibility ?? EventVisibilityEnum::PUBLIC;
        $hasPreliminaryParticipants = $draft->participants()->where('role', EventParticipantRoleEnum::PARTICIPANT->value)
            ->whereIn('status', [EventParticipantStatusEnum::CONFIRMED->value, EventParticipantStatusEnum::TENTATIVE->value])->exists();
        $draft->forceFill(['status' => EventStatusEnum::PUBLISHED, 'visibility' => $visibility, 'draft_date' => null, 'draft_duration_minutes' => null,
            'participation_confirmation_version' => $draft->participation_confirmation_version + (int) $hasPreliminaryParticipants])->save();
        if ($hasPreliminaryParticipants) {
            $draft->participants()->where('role', EventParticipantRoleEnum::ORGANIZER->value)
                ->update(['confirmation_version' => $draft->participation_confirmation_version]);
        }
        $ids = $draft->draft_telegram_chat_ids ?? [];
        if ($ids !== []) {
            try {
                app(EventManagementAccess::class)->assertAllows($draft, $actor, \App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum::MANAGE_TELEGRAM_PUBLICATIONS);
                app(PrepareTelegramEventPublicationsHandler::class)->handle($draft, $ids, $draft->draft_telegram_publication_mode ?? 'card');
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['telegram_chat_ids' => $exception->getMessage()]);
            }
        }
        if ($draft->participants()->where('role', EventParticipantRoleEnum::ORGANIZER->value)->where('status', EventParticipantStatusEnum::CONFIRMED->value)->exists()) {
            app(SocialWallService::class)->appendSystem('event', $draft->id, $actor->user, 'event_rsvp_changed', [
                'from' => null, 'to' => EventParticipantStatusEnum::CONFIRMED->value,
                'confirmation_version' => $draft->participation_confirmation_version,
            ]);
        }
        // Publication is not an implicit request to rent a hall.
        DB::afterCommit(fn () => event(new EventChanged($draft->id)));
    }

    public function summary(Event $draft, string $section): string
    {
        return match ($section) {
            'base' => $draft->type->label().' · '.$draft->title,
            'schedule' => implode(' · ', array_filter([$draft->venue?->name, $draft->court?->name,
                $draft->starts_at?->setTimezone(config('app.timezone'))->format('d.m.Y H:i') ?? $draft->draft_date?->format('d.m.Y')])) ?: 'Не указано',
            'participants' => $draft->max_participants ? 'До '.$draft->max_participants.' участников' : 'Без ограничения',
            'pricing' => $draft->is_paid ? 'Платное мероприятие' : 'Бесплатное мероприятие',
            'rental' => ($draft->sourceBooking ?? $draft->booking)?->status?->label() ?? (isset($draft->draft_rental_estimate['minor'])
                ? 'Оценка аренды: '.number_format($draft->draft_rental_estimate['minor'] / 100, 2, ',', ' ').' руб.' : 'Заявка не отправлена'),
            'settings' => ($draft->draft_visibility ?? EventVisibilityEnum::PUBLIC)->label(),
        };
    }
}
