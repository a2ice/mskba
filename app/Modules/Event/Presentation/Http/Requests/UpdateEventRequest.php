<?php

namespace App\Modules\Event\Presentation\Http\Requests;

use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'venue_id' => ['required_with:starts_at,duration_minutes,venue_court_id', 'integer', 'exists:venues,id'],
            'venue_court_id' => [
                'nullable',
                'integer',
                Rule::exists('venue_courts', 'id')->where(fn ($query) => $query
                    ->where('venue_id', (int) $this->input('venue_id'))
                    ->whereNull('deleted_at')),
            ],
            'booking_scope' => ['nullable', Rule::enum(VenueBookingScopeEnum::class)],
            'title' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::enum(EventTypeEnum::class)],
            'visibility' => ['required', Rule::enum(EventVisibilityEnum::class)],
            'publish_to_telegram' => ['sometimes', 'boolean'],
            'telegram_publication_mode' => ['sometimes', Rule::in(['card', 'card_with_poll'])],
            'telegram_publication_actions' => ['sometimes', 'array', 'max:50'],
            'telegram_publication_actions.*' => ['nullable', Rule::in(\App\Modules\Telegram\Application\UseCases\PrepareTelegramEventPublicationsHandler::ACTIONS)],
            'telegram_chat_ids' => [
                Rule::requiredIf($this->boolean('publish_to_telegram')),
                'array', 'min:1',
            ],
            'telegram_chat_ids.*' => [
                'integer', 'distinct',
                Rule::exists('telegram_chats', 'id')->where('is_active', true)->where('publishes_events', true),
            ],
            'description' => ['nullable', 'string', 'max:5000'],
            'participant_invitation_policy' => ['sometimes', Rule::in(['auto', 'allow', 'deny'])],
            'discussion_enabled' => ['sometimes', 'boolean'],
            'report_comments_enabled' => ['sometimes', 'boolean'],
            'event_time_only' => ['sometimes', 'boolean'],
            'revision_reason' => ['nullable', 'string', 'max:255'],
            'starts_at' => ['required_with:venue_id,duration_minutes,venue_court_id', 'date'],
            'duration_minutes' => ['required_with:venue_id,starts_at,venue_court_id', 'integer', 'min:1', 'max:1440'],
            'max_participants' => ['nullable', 'integer', 'min:2', 'max:500'],
            ...\App\Modules\Event\Application\Services\EventParticipationPricing::rules(),
            ...\App\Modules\Event\Application\Services\EventTimeComment::rules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'venue_id.required_with' => 'Выберите площадку для переноса мероприятия.',
            'starts_at.required_with' => 'Укажите новое время начала.',
            'duration_minutes.required_with' => 'Выберите длительность мероприятия.',
            'duration_minutes.min' => 'Длительность должна быть больше нуля.',
            'duration_minutes.max' => 'Мероприятие должно завершиться в течение суток.',
            'max_participants.min' => 'Вместимость должна учитывать организатора и хотя бы одного участника.',
        ];
    }
}
