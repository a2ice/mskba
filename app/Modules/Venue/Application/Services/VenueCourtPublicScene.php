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
            ];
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
        $bannerConfig = null;
        if ($banner && in_array($banner['mode'] ?? null, ['text', 'image'], true)) {
            $url = $media->get('court_banner')?->publicUrl();
            if ($banner['mode'] === 'text' || $url) {
                $bannerConfig = [
                    'mode' => $banner['mode'], 'wall' => $banner['wall'],
                    'width' => (float) $banner['width_meters'] * $factor, 'height' => (float) $banner['height_meters'],
                    'text' => $banner['text'] ?? '', 'backgroundMode' => $banner['background_mode'] ?? 'solid',
                    'background' => $banner['background_color'] ?? '#ffffff', 'textColor' => $banner['text_color'] ?? '#18212b',
                    'url' => $url ?? '',
                ];
            }
        }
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
                'walls' => $indoor ? $walls : null, 'banner' => $bannerConfig, 'centerLogo' => $logoConfig,
                'entrance' => $entranceConfig,
                'mount' => $visual['mount'] ?? 'fixed', 'board' => $visual['board'] ?? 'glass',
                'padding' => (bool) ($visual['padding'] ?? false),
                'keyFill' => $marking !== 'none' && (bool) ($visual['key_fill'] ?? false),
                'centerCircle' => $half || $marking === 'none' ? 'none' : ($visual['center_circle'] ?? ($marking === 'good' ? (($visual['center_fill'] ?? false) ? 'filled' : 'outline') : 'none')),
                'threePoint' => $marking !== 'none' && (bool) ($visual['three_point'] ?? ($marking === 'good')),
                'keyMarking' => isset($visual['key_marking']) ? (bool) $visual['key_marking'] : null,
                'benchPosition' => $visual['bench_position'] ?? 'long',
                'benchSides' => $visual['bench_sides'] ?? null,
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
