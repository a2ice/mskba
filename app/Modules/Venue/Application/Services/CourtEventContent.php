<?php

namespace App\Modules\Venue\Application\Services;

use App\Support\PublicDate;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Support\Facades\Cache;

/** Public, court-scoped event content. No personalized participation data. */
final class CourtEventContent
{
    /** Fresh authorization/time filtering; only formatting is cached. */
    public static function forCourt(VenueCourt $court): array
    {
        $now = now();
        $courts = VenueCourt::query()->published()->where('venue_id', $court->venue_id)
            ->orderBy('sort_order')->orderBy('id')->get()->keyBy('id');

        $events = Event::query()->where('venue_id', $court->venue_id)
            ->where('status', EventStatusEnum::PUBLISHED->value)
            ->where('visibility', EventVisibilityEnum::PUBLIC->value)
            ->whereNotNull('starts_at')->where('ends_at', '>', $now)
            ->where(function ($query) use ($courts) {
                $query->whereNull('venue_court_id')->orWhereIn('venue_court_id', $courts->keys());
            })
            ->orderBy('starts_at')->orderBy('id')->get();

        return $events->map(function (Event $event) use ($courts, $now) {
            $name = $courts->count() > 1 ? $courts->get($event->venue_court_id)?->publicName() : null;
            $timezone = (string) config('app.timezone', 'Europe/Moscow');
            $start = $event->starts_at->setTimezone($timezone);
            $end = $event->ends_at->setTimezone($timezone);
            $key = 'court-event-content:v2:'.hash('sha256', json_encode([
                $event->id, $event->title, $start->toIso8601String(), $end->toIso8601String(), $name,
            ], JSON_THROW_ON_ERROR));
            $content = Cache::remember($key, 300, fn () => self::format(
                (int) $event->id, (string) $event->title, $start, $end, $name,
            ));

            return $content + ['courtId' => $event->venue_court_id === null ? null : (int) $event->venue_court_id,
                'ongoing' => $event->starts_at <= $now, 'startsAt' => $event->starts_at->getTimestamp()];
        })->sortBy(fn ($item) => [
            $item['courtId'] === (int) $court->id ? 0 : ($item['courtId'] === null ? 1 : 2),
            $item['ongoing'] ? 0 : 1, $item['startsAt'], $item['id'],
        ], SORT_REGULAR)->values()->all();
    }

    public static function format(int $id, string $title, \DateTimeInterface $start, \DateTimeInterface $end, ?string $courtName): array
    {
        $sameDay = $start->format('Y-m-d') === $end->format('Y-m-d');
        $last = PublicDate::variants($end);
        $times = [];
        foreach (PublicDate::variants($start) as $index => $label) {
            if ($index >= 2 && $start->format('Y') !== $end->format('Y')) {
                break;
            }
            $times[] = $label.' · '.$start->format('H:i').'–'.($sameDay ? '' : $last[$index].' ').$end->format('H:i');
        }

        return [
            'id' => $id,
            'title' => trim($title),
            'time' => $times[1],
            'timeVariants' => $times,
            'court' => $courtName,
        ];
    }

    public static function select(array $items, ?int $eventId = null): ?array
    {
        if ($eventId === null) {
            return $items[0] ?? null;
        }
        foreach ($items as $item) {
            if ($item['id'] === $eventId) {
                return $item;
            }
        }

        return null;
    }
}
