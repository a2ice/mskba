<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\ContextualActionIntents;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** On-demand content, shared formatting only. Never cache viewer participation. */
final class CourtStatisticContent
{
    public static function forCourt(VenueCourt $court, ?User $viewer): array
    {
        $table = $court->visual_settings['information_table'] ?? [];
        abort_unless(($table['enabled'] ?? false) && ($table['statistic'] ?? false), 404);
        if (($table['context'] ?? 'event') === 'advertising') {
            $banner = $court->visual_settings['banner'] ?? [];
            $text = trim($table['advertising_text'] ?? '');
            if ($text === '' && ($banner['mode'] ?? null) === 'text') {
                $text = trim($banner['text'] ?? '');
            }
            return ['context'=>'advertising', 'text'=>$text !== '' ? $text : 'Дополнительной информации о рекламе пока нет.'];
        }

        $items = CourtEventContent::forCourt($court);
        $events = Event::query()->where('venue_id', $court->venue_id)
            ->where('status','published')->where('visibility','public')
            ->where('ends_at','>',now())->whereIn('id', array_column($items, 'id'))->get()->keyBy('id');
        $viewer = $viewer?->canonical();
        $ready = $viewer !== null && app(ContextualActionIntents::class)->ready($viewer);
        $identity = app(EventIdentityParticipationService::class);
        $result = [];
        foreach ($items as $item) {
            $event = $events->get($item['id']);
            if (!$event) continue;
            $facts = [
                'title'=>$item['title'], 'time'=>$item['time'], 'court'=>$item['court'],
                'type'=>$event->type?->label(), 'confirmed'=>(bool)$event->time_confirmed,
                'paid'=>(bool)$event->is_paid, 'cost'=>$event->participant_cost_minor,
                'limit'=>$event->max_participants,
                'description'=>Str::limit(trim(strip_tags((string)$event->description)), 450, '…'),
            ];
            $key = 'court-statistic-content:v1:'.hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR));
            $text = Cache::remember($key, 300, fn()=>self::describe($facts));
            $participant = $viewer ? $identity->effectiveParticipant($event,$viewer) : null;
            $status = $participant?->confirmation_version === $event->participation_confirmation_version
                ? $participant?->status?->value : null;
            $result[] = $item + [
                'text'=>$text,'open'=>!$event->isClosed()&&!$event->hasEnded(),
                'answer'=>in_array($status,['confirmed','tentative','left'],true)?$status:null,
                'participationUrl'=>route('events.participation',$event->routeIdentifier(),false),
                'onboardingUrl'=>route('contextual.event.stage',$event->routeIdentifier(),false),
            ];
        }
        return ['context'=>'event','ready'=>$ready,'events'=>$result];
    }

    public static function describe(array $facts): string
    {
        $text = 'У нас '.($facts['type'] ? mb_strtolower($facts['type']).' — ' : '').'«'.$facts['title'].'».';
        $text .= ' Время: '.$facts['time'].'.';
        if (!$facts['confirmed']) $text .= ' Дата и время предварительные.';
        if ($facts['court']) $text .= ' Место: '.$facts['court'].'.';
        if (!$facts['paid']) $text .= ' Участие бесплатное.';
        elseif ($facts['cost'] !== null) $text .= ' Стоимость участия: '.number_format($facts['cost']/100, ($facts['cost']%100)===0?0:2, ',', ' ').' ₽.';
        else $text .= ' Участие платное, стоимость уточняется.';
        if ($facts['limit']) $text .= ' Лимит участников: '.$facts['limit'].'.';
        if ($facts['description'] !== '') $text .= ' '.$facts['description'];
        return $text;
    }
}
