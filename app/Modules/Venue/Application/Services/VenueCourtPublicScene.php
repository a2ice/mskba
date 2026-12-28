<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Venue\Domain\Models\VenueCourt;

/** A read-only projection of the selected, already authorized court. */
final class VenueCourtPublicScene
{
    public static function forCourt(VenueCourt $court, int $hoops, ?string $legacyMarking): ?array
    {
        $environment = $court->environment?->value;
        if (! in_array($environment, ['indoor', 'outdoor'], true)) {
            return null;
        }
        $visual = $court->visual_settings ?? [];
        $half = $hoops === 1;
        $known = (float) $court->length_meters > 0 && (float) $court->width_meters > 0;
        $length = $known ? (float) $court->length_meters : ($half ? 14 : 28);
        $width = $known ? (float) $court->width_meters : 15;
        $factor = min(1, 60 / max($length, $width));
        $indoor = $environment === 'indoor';
        $surface = $court->surface_type?->value ?? 'other';
        $marking = $court->marking_condition?->value ?? $legacyMarking ?? 'none';
        $tints = ['parquet' => '#ffffff', 'sports_pvc' => '#7eafbd', 'rubber' => '#728f8e', 'rubber_crumb' => '#aa6654', 'asphalt' => '#6e7278', 'concrete' => '#c0c0c0', 'acrylic' => '#438c80', 'other' => '#bdbdbd'];
        $amenities = $court->amenities->pluck('alias');
        $walls = [];
        foreach ($visual['walls'] ?? [] as $id => $wall) {
            if (! in_array($id, VenueCourtVisualConfiguration::WALLS, true)) {
                continue;
            }
            $walls[$id] = [
                'mode' => $wall['mode'] ?? 'single',
                'bottomColor' => $wall['bottom_color'] ?? $visual['wall_color'] ?? '#b9c6c7',
                'topColor' => $wall['top_color'] ?? '#f2f2ef',
                'bottomPercent' => (int) ($wall['bottom_percent'] ?? 40),
            ];
        }
        $entrance = $visual['entrance'] ?? null;
        $entranceConfig = null;
        if (($entrance['enabled'] ?? false) && ($indoor || $amenities->contains('fence'))) {
            $entranceConfig = [
                'wall' => $entrance['wall'], 'width' => (float) $entrance['width_meters'] * $factor,
                'height' => (float) $entrance['height_meters'], 'position' => (int) $entrance['position_percent'],
                'type' => 'exit', 'hasDoor' => (bool) ($entrance['has_door'] ?? true), 'doorColor' => $entrance['door_color'] ?? null,
                'adjacent' => CourtAdjacentArea::scene($entrance['adjacent'] ?? null, $indoor),
                'doorSwing' => $entrance['door_swing'] ?? 'auto',
                'sign' => ['mode' => $entrance['sign_mode'] ?? 'none', 'icon' => $entrance['sign_icon'] ?? 'info',
                    'text' => $entrance['sign_text'] ?? '', 'fontSize' => (int) ($entrance['sign_font_size'] ?? 28)],
            ];
        }
        $passages = [];
        if ($indoor) {
            $targets = VenueCourt::query()->published()->where('venue_id', $court->venue_id)
                ->where('id', '!=', $court->id)->orderBy('id')->get()->keyBy('id');
            $venueIdentifier = $court->venue->routeIdentifier();
            $targetUrl = fn (VenueCourt $target) => route('venues.courts.3d', [
                $venueIdentifier, $target->routeIdentifier(), 'from_court' => $court->id,
            ], false);
            foreach ($visual['passages'] ?? [] as $passage) {
                $target = $targets->get($passage['target_court_id'] ?? null);
                $passages[] = [
                    'type' => $passage['type'], 'wall' => $passage['wall'],
                    'width' => (float) $passage['width_meters'] * $factor, 'height' => (float) $passage['height_meters'],
                    'position' => (float) $passage['position_percent'], 'hasDoor' => (bool) ($passage['has_door'] ?? true), 'doorColor' => $passage['door_color'] ?? null,
                    'targetUrl' => $target ? $targetUrl($target) : null, 'targetCourtId' => $target?->id,
                    ...(in_array($passage['type'], ['exit','passage'], true) ? ['adjacent' => CourtAdjacentArea::scene($passage['adjacent'] ?? null, true)] : []),
                    'doorSwing' => $passage['door_swing'] ?? 'auto',
                    'sign' => ['mode' => $passage['sign_mode'] ?? 'none', 'icon' => $passage['sign_icon'] ?? 'info',
                        'text' => $passage['sign_text'] ?? '', 'fontSize' => (int) ($passage['sign_font_size'] ?? 28)],
                ];
            }
            // A passage configured at the entrance's exact location is the
            // entrance itself; do not generate two adjacent copies of one doorway.
            if ($entranceConfig) {
                foreach ($passages as $index => $passage) {
                    if ($passage['type'] === 'passage' && $passage['targetUrl']
                        && $passage['wall'] === $entranceConfig['wall']
                        && abs($passage['position'] - $entranceConfig['position']) <= 5) {
                        $entranceConfig['type'] = 'passage';
                        $entranceConfig['targetUrl'] = $passage['targetUrl'];
                        $entranceConfig['targetCourtId'] = $passage['targetCourtId'];
                        if (! isset($entrance['adjacent']) && isset($passage['adjacent'])) {
                            $entranceConfig['adjacent'] = $passage['adjacent'];
                        }
                        if (! isset($entrance['door_swing'])) {
                            $entranceConfig['doorSwing'] = $passage['doorSwing'] ?? 'auto';
                        }
                        if (($entranceConfig['sign']['mode'] ?? 'none') === 'none') {
                            $entranceConfig['sign'] = $passage['sign'];
                        }
                        unset($passages[$index]);
                        $passages = array_values($passages);
                        break;
                    }
                }
            }
            // An incoming passage is paired with an existing reciprocal passage,
            // or with this hall's configured entrance (without adding a duplicate).
            foreach ($targets as $source) {
                $incoming = collect($source->visual_settings['passages'] ?? [])
                    ->first(fn ($p) => ($p['type'] ?? null) === 'passage' && (int) ($p['target_court_id'] ?? 0) === $court->id);
                if (! $incoming || (int) ($entranceConfig['targetCourtId'] ?? 0) === $source->id || collect($passages)->contains(fn ($p) => (int) ($p['targetCourtId'] ?? 0) === $source->id)) {
                    continue;
                }
                if ($entranceConfig && $entranceConfig['type'] === 'exit') {
                    $entranceConfig['type'] = 'passage';
                    $entranceConfig['targetUrl'] = $targetUrl($source);
                    $entranceConfig['targetCourtId'] = $source->id;
                } else {
                    // Without a configured counterpart, mirror the incoming
                    // opening. Additional incoming links get their own passage.
                    $wall = $incoming['wall'];
                    $reverse = [
                        'wall' => substr($wall, 0, -1).(str_ends_with($wall, '1') ? '2' : '1'),
                        'width' => (float) $incoming['width_meters'] * $factor,
                        'height' => (float) $incoming['height_meters'],
                        'position' => 100 - (float) $incoming['position_percent'],
                        'type' => 'passage', 'hasDoor' => (bool) ($incoming['has_door'] ?? true),
                        'doorColor' => $incoming['door_color'] ?? null,
                        'targetUrl' => $targetUrl($source), 'targetCourtId' => $source->id,
                        'adjacent' => CourtAdjacentArea::scene(null, true),
                    ];
                    if (! $entranceConfig) {
                        $entranceConfig = $reverse;
                    } else {
                        $passages[] = $reverse;
                    }
                }
            }
        }
        $banner = $indoor ? ($visual['banner'] ?? null) : null;
        $logo = $visual['center_logo'] ?? null;
        // Do not mix these assets into the photo gallery or read other courts' media.
        $collections = [];
        if (($banner['mode'] ?? null) === 'image') {
            $collections[] = 'court_banner';
        }
        if ($logo['enabled'] ?? false) {
            $collections[] = 'court_center_logo';
        }
        $media = $collections === [] ? collect() : $court->media()
            ->whereIn('collection', $collections)->orderByDesc('id')->get()->unique('collection')->keyBy('collection');
        $table = $indoor ? ($visual['information_table'] ?? null) : null;
        $eventBanner = ($banner['mode'] ?? null) === 'event';
        $eventFlyers = ($table['enabled'] ?? false) && ($table['flyer_mode'] ?? null) === 'events';
        $events = ($eventBanner || $eventFlyers) ? CourtEventContent::forCourt($court) : [];
        $bannerConfig = null;
        if ($banner && in_array($banner['mode'] ?? null, ['text', 'image', 'event'], true)) {
            $url = $media->get('court_banner')?->publicUrl();
            if ($banner['mode'] !== 'image' || $url) {
                $bannerConfig = [
                    'mode' => $banner['mode'], 'wall' => $banner['wall'],
                    'width' => (float) $banner['width_meters'] * $factor, 'height' => (float) $banner['height_meters'],
                    'bottom' => isset($banner['bottom_meters']) ? (float)$banner['bottom_meters'] : null,
                    'text' => $banner['text'] ?? '', 'backgroundMode' => $banner['background_mode'] ?? 'solid',
                    'background' => $banner['background_color'] ?? '#ffffff', 'textColor' => $banner['text_color'] ?? '#18212b',
                    'url' => $url ?? '',
                    ...($eventBanner ? [
                        'event' => CourtEventContent::select($events, isset($banner['event_id']) ? (int) $banner['event_id'] : null),
                        'hasMore' => count($events) > 1,
                    ] : []),
                ];
            }
        }
        $statisticColor = ($table['statistic'] ?? false) ? (VenueCourt::query()->published()->where('venue_id', $court->venue_id)->orderBy('id')->first()?->visual_settings['center_color'] ?? '#a96a42') : null;
        $tableConfig = ($table['enabled'] ?? false) ? [
            'wall' => $table['wall'], 'position' => (float) ($table['position_percent'] ?? 50),
            'statistic' => (bool) ($table['statistic'] ?? false),
            ...VenueCourtVisualConfiguration::statisticAppearance($table, now(config('app.timezone'))), 'context' => $table['context'] ?? 'event',
            'leaflets' => CourtLeafletContent::items($table, $events),
            'courtId' => $court->id, 'venueShirtColor' => $statisticColor,
        ] : null;
        $scoreboard = $indoor ? ($visual['scoreboard'] ?? null) : null;
        $scoreboardConfig = ($scoreboard['enabled'] ?? false) ? [
            'wall'=>$scoreboard['wall'], 'width'=>(float)$scoreboard['width_meters']*$factor,
            'height'=>(float)$scoreboard['height_meters'], 'bottom'=>(float)$scoreboard['bottom_meters'],
            'position'=>(float)$scoreboard['position_percent'],
        ] : null;
        $logoConfig = null;
        if (($logo['enabled'] ?? false) && ($url = $media->get('court_center_logo')?->publicUrl())) {
            $logoConfig = [
                'diameter' => (float) $logo['circle_size'] * $factor,
                'scale' => (int) $logo['logo_scale'] / 100,
                'rotation' => (int) $logo['rotation_deg'],
                'backgroundMode' => $logo['background_mode'],
                'background' => $logo['background_color'] ?? '#ffffff',
                'overflow' => (bool) $logo['allow_overflow'], 'url' => $url,
            ];
        }

        return [
            'schematic' => $visual === [] || ! $known || ($indoor && $court->ceiling_height_meters === null),
            'config' => [
                'valid' => true, 'half' => $half, 'L' => $length * $factor, 'W' => $width * $factor,
                'known' => $known, 'indoor' => $indoor, 'surface' => $surface, 'marking' => $marking,
                'ceiling' => (float) ($court->ceiling_height_meters ?? 7.5),
                'surfaceColor' => $visual['surface_color'] ?? ($tints[$surface] ?? '#bdbdbd'),
                'lineColor' => $visual['line_color'] ?? '#ffffff',
                'threePointColor' => $visual['three_point_color'] ?? $visual['line_color'] ?? '#ffffff',
                'keyLineColor' => $visual['key_line_color'] ?? $visual['line_color'] ?? '#ffffff',
                'freeThrowInner' => $visual['free_throw_inner'] ?? 'solid',
                'innerMarking' => $visual['inner_marking'] ?? 'none',
                'innerMarkingColor' => $visual['inner_marking_color'] ?? '#d63b35',
                'innerMarkingLength' => (float) ($visual['inner_marking_length'] ?? 18) * $factor,
                'innerMarkingWidth' => (float) ($visual['inner_marking_width'] ?? 9) * $factor,
                'keyColor' => $visual['key_color'] ?? '#a96a42',
                'centerColor' => $visual['center_color'] ?? '#a96a42',
                'mountColor' => $visual['mount_color'] ?? '#40525c',
                'backboardTargetColor' => $visual['backboard_target_color'] ?? '#ffffff',
                'wallColor' => $visual['wall_color'] ?? '#b9c6c7',
                'walls' => $indoor ? $walls : null, 'banner' => $bannerConfig, 'scoreboard' => $scoreboardConfig, 'informationTable' => $tableConfig, 'centerLogo' => $logoConfig,
                'entrance' => $entranceConfig, 'passages' => $passages,
                'mount' => $visual['mount'] ?? 'fixed', 'board' => $visual['board'] ?? 'glass',
                'padding' => (bool) ($visual['padding'] ?? false),
                'keyFill' => $marking !== 'none' && (bool) ($visual['key_fill'] ?? false),
                'centerCircle' => $half || $marking === 'none' ? 'none' : ($visual['center_circle'] ?? ($marking === 'good' ? (($visual['center_fill'] ?? false) ? 'filled' : 'outline') : 'none')),
                'threePoint' => $marking !== 'none' && (bool) ($visual['three_point'] ?? ($marking === 'good')),
                'keyMarking' => isset($visual['key_marking']) ? (bool) $visual['key_marking'] : null,
                'seatType' => $visual['seat_type'] ?? 'bench',
                'seatColorMode' => $visual['seat_color_mode'] ?? 'two',
                'seatColor' => $visual['seat_color'] ?? (($visual['seat_type'] ?? 'bench') === 'chair' ? '#171717' : '#9f7753'),
                'seatFrameColor' => $visual['seat_frame_color'] ?? (($visual['seat_type'] ?? 'bench') === 'chair' ? '#171717' : '#b9c0c5'),
                'rollColor' => $visual['roll_color'] ?? '#66757c',
                'sideHoops' => $indoor ? ($visual['side_hoops'] ?? null) : null,
                'benchPosition' => $visual['bench_position'] ?? 'long',
                'benchSides' => $visual['bench_sides'] ?? null,
                'protectionNets' => $indoor ? ($visual['protection_nets'] ?? null) : null,
                'protectionNetSettings' => $indoor ? ($visual['protection_net_settings'] ?? null) : null,
                'windowSides' => $indoor ? ($visual['window_sides'] ?? null) : null,
                'windowSill' => isset($visual['window_sill']) ? (float) $visual['window_sill'] : null,
                'windowHeight' => isset($visual['window_height']) ? (float) $visual['window_height'] : null,
                'windows' => $indoor && (bool) ($visual['windows'] ?? false),
                'wallPads' => $indoor && (bool) ($visual['wall_pads'] ?? false),
                'net' => $amenities->contains('hoop-nets'), 'netType' => $visual['net_type'] ?? 'rope', 'fence' => $amenities->contains('fence'),
                'lights' => $amenities->contains('lighting'),
                'bench' => $amenities->contains('benches') || $amenities->contains('team-benches'),
            ],
        ];
    }
}
