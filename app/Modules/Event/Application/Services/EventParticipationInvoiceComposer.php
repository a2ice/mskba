<?php

namespace App\Modules\Event\Application\Services;

use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Validation\ValidationException;

final class EventParticipationInvoiceComposer
{
    public const TOKENS = ['{event}', '{participant}', '{organizer}', '{date}', '{venue}', '{amount}'];

    public static function defaults(): array
    {
        return [
            'title' => 'Счёт за участие: {event}',
            'description' => "Участник: {participant}\nМероприятие: {event}\nДата: {date}\nМесто: {venue}\nК оплате: {amount}",
            'payment_instructions' => 'Согласуйте способ оплаты с организатором {organizer}.',
        ];
    }

    public static function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:190'],
            'description' => ['required', 'string', 'max:3000'],
            'payment_instructions' => ['nullable', 'string', 'max:4000'],
        ];
    }

    public function validateTemplate(array $template): array
    {
        $template = validator($template, self::rules())->validate();
        foreach ($template as $field => $value) {
            preg_match_all('/\{[^{}]+\}/u', (string) $value, $matches);
            if (array_diff($matches[0], self::TOKENS)) {
                throw ValidationException::withMessages([$field => 'В шаблоне есть неизвестные подстановки.']);
            }
        }

        return [...$template, 'payment_instructions' => $template['payment_instructions'] ?? ''];
    }

    public function render(Event $event, User $payer, array $terms, array $template): array
    {
        $owner = $event->organizerActor?->user?->canonical();
        $values = [
            '{event}' => $event->title,
            '{participant}' => $payer->nickname ?: $payer->username ?: 'Участник',
            '{organizer}' => $owner?->nickname ?: $owner?->username ?: 'Организатор',
            '{date}' => $event->starts_at?->setTimezone(config('app.timezone'))->format('d.m.Y H:i') ?? 'Уточняется',
            '{venue}' => implode(' · ', array_filter([$event->venue?->name, $event->court?->name])),
            '{amount}' => number_format($terms['amount_minor'] / 100, 2, ',', ' ').' ₽',
        ];
        return array_map(fn ($value) => strtr((string) $value, $values), $this->validateTemplate($template));
    }
}
