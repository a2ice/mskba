<?php

namespace App\Modules\Venue\Application\Services;

/** Public, factual text for a 3D overview; no simulated detail is presented as a verified amenity. */
final class Court3dPage
{
    public static function withOpeningHours(array $config, array $week): array
    {
        $lines = ['График работы'];
        $days = ['Пн','Вт','Ср','Чт','Пт','Сб','Вс'];
        $groups = [];
        foreach ($week as $index => $day) {
            $intervals = $day['intervals'] ?? null;
            $hours = $intervals === null ? 'Не указан' : ($intervals === [] ? 'Выходной' : implode(', ', array_map(
                fn ($period) => $period['startsAt'].'–'.$period['endsAt'], $intervals)));
            if ($groups !== [] && $groups[array_key_last($groups)]['hours'] === $hours) {
                $groups[array_key_last($groups)]['last'] = $days[$index] ?? $day['weekday'];
            } else {
                $groups[] = ['first'=>$days[$index] ?? $day['weekday'],'last'=>$days[$index] ?? $day['weekday'],'hours'=>$hours];
            }
        }
        foreach ($groups as $group) {
            $lines[] = $group['first'].($group['last'] === $group['first'] ? '' : '–'.$group['last']).': '.$group['hours'];
        }
        if ($groups === []) $lines[] = 'Не указан';
        $apply = static function (array $portal) use ($lines): array {
            if (($portal['sign']['mode'] ?? null) === 'hours') {
                $portal['sign']['text'] = implode("\n", $lines);
                $portal['sign']['icon'] = 'schedule';
            }
            return $portal;
        };
        if (is_array($config['entrance'] ?? null)) $config['entrance'] = $apply($config['entrance']);
        $config['passages'] = array_map($apply, $config['passages'] ?? []);
        return $config;
    }

    public static function seo(string $venue, array $court, array $preview, array $amenities, ?string $address): array
    {
        $config = $preview['config'];
        $noun = $config['indoor'] ? 'баскетбольного зала' : 'баскетбольного корта';
        $title = '3D-обзор '.$noun.' «'.$court['name'].'» — '.$venue.' | MSKBA';
        $sentences = ['Виртуальный 3D-обзор '.$noun.' «'.$court['name'].'» ('.$venue.').'];
        $types = array_column($config['passages'] ?? [], 'type');
        $aliases = array_map(static fn ($a) => is_array($a) ? ($a['alias'] ?? '') : ($a->alias ?? ''), $amenities);
        $features = [];
        if (in_array('locker_men', $types, true) && in_array('locker_women', $types, true)) $features[] = 'мужская и женская раздевалки';
        elseif (in_array('locker_men', $types, true)) $features[] = 'мужская раздевалка';
        elseif (in_array('locker_women', $types, true)) $features[] = 'женская раздевалка';
        if (in_array('locker_shared', $types, true)) $features[] = 'общая раздевалка';
        $hasLocker = (bool) array_intersect($aliases, ['locker-room','locker-rooms','changing-room','changing-rooms']);
        $hasShower = (bool) array_intersect($aliases, ['shower','showers']);
        if (in_array('toilet', $types, true)) $features[] = 'туалет';
        if (in_array('storage', $types, true)) $features[] = 'подсобка';
        if ($features) {
            $last = array_pop($features);
            $sentences[] = 'В 3D-модели: '.($features ? implode(', ', $features).' и ' : '').$last.'.';
        }
        $amenityFeatures = [];
        if ($hasLocker && !in_array('locker_men', $types, true) && !in_array('locker_women', $types, true) && !in_array('locker_shared', $types, true)) $amenityFeatures[] = 'раздевалка';
        if ($hasShower) $amenityFeatures[] = 'душ';
        if ($amenityFeatures) $sentences[] = 'В опциях площадки: '.implode(' и ', $amenityFeatures).'.';
        $equipment = [];
        if (($court['lengthMeters'] ?? 0)>0 && ($court['widthMeters'] ?? 0)>0) $equipment[] = (float) $court['lengthMeters'].' × '.(float) $court['widthMeters'].' м';
        $equipment[] = ($court['hoopsCount'] ?? 2) === 1 ? 'одно основное кольцо' : 'два основных кольца';
        $sideCount = array_sum(array_map(static fn ($s) => (int) ($s['count'] ?? 0), $config['sideHoops'] ?? []));
        if ($sideCount) $equipment[] = 'боковые тренировочные корзины: '.$sideCount;
        if ($config['lights'] ?? false) $equipment[] = 'освещение';
        $sentences[] = ucfirst(implode(', ', $equipment)).'.';
        if ($address) $sentences[] = 'Адрес: '.$address.'.';
        $sentences[] = 'Осмотр от первого и третьего лица, виртуальная тренировка.';
        $description = '';
        foreach ($sentences as $sentence) {
            $candidate = trim($description.' '.$sentence);
            if ($description !== '' && mb_strlen($candidate)>245) break;
            $description = $candidate;
        }
        return ['title'=>$title, 'description'=>$description, 'text'=>implode(' ', $sentences)];
    }
}
