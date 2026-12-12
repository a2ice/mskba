<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Venue\Domain\Enums\VenueMarkingConditionEnum;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The persisted court configuration contains facts, not camera state or preview defaults. */
final class VenueCourtVisualConfiguration
{
    private const COLORS = [
        'surface_color', 'line_color', 'key_color', 'center_color', 'mount_color', 'wall_color',
        'three_point_color', 'key_line_color', 'inner_marking_color', 'backboard_target_color',
    ];

    private const FLAGS = ['key_fill', 'center_fill', 'padding', 'windows', 'wall_pads', 'three_point', 'key_marking'];

    public const WALLS = ['long_1', 'long_2', 'end_1', 'end_2'];

    public static function rules(string $prefix = ''): array
    {
        $keys = [...self::COLORS, ...self::FLAGS, 'mount', 'board', 'net_type', 'walls', 'banner', 'center_logo', 'center_circle', 'bench_position',
            'three_point_color_mode', 'key_line_color_mode', 'free_throw_inner', 'inner_marking', 'inner_marking_length', 'inner_marking_width', 'entrance', 'window_sides', 'window_sill', 'window_height', 'bench_sides'];
        $rules = [
            $prefix.'ceiling_height_meters' => ['nullable', 'numeric', 'between:2,30'],
            $prefix.'marking_condition' => ['nullable', Rule::enum(VenueMarkingConditionEnum::class)],
            $prefix.'visual_settings' => ['nullable', 'array:'.implode(',', $keys)],
            $prefix.'visual_settings.mount' => ['nullable', Rule::in(['fixed', 'mobile', 'ceiling', 'wall'])],
            $prefix.'visual_settings.board' => ['nullable', Rule::in(['glass', 'opaque'])],
            $prefix.'visual_settings.net_type' => ['nullable', Rule::in(['rope', 'metal'])],
        ];

        foreach (self::COLORS as $key) {
            $rules[$prefix.'visual_settings.'.$key] = ['nullable', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        }
        foreach (self::FLAGS as $key) {
            $rules[$prefix.'visual_settings.'.$key] = ['nullable', 'boolean'];
        }

        $rules[$prefix.'visual_settings.window_sides'] = ['nullable', 'array:long_1,long_2'];
        foreach (['long_1', 'long_2'] as $side) {
            $rules[$prefix.'visual_settings.window_sides.'.$side] = ['boolean'];
        }
        $rules[$prefix.'visual_settings.window_sill'] = ['nullable', 'numeric', 'between:0,29'];
        $rules[$prefix.'visual_settings.window_height'] = ['nullable', 'numeric', 'between:0.3,30'];
        $rules[$prefix.'visual_settings.bench_sides'] = ['nullable', 'array:'.implode(',', self::WALLS)];
        foreach (self::WALLS as $side) {
            $key = $prefix.'visual_settings.bench_sides.'.$side;
            $rules[$key] = ['array:enabled,count'];
            $rules[$key.'.enabled'] = ['required_with:'.$key, 'boolean'];
            $rules[$key.'.count'] = ['required_with:'.$key, 'integer', 'in:1,2'];
        }

        $rules[$prefix.'visual_settings.center_circle'] = ['nullable', Rule::in(['none', 'outline', 'filled'])];
        $rules[$prefix.'visual_settings.bench_position'] = ['nullable', Rule::in(['long', 'short', 'both', 'short_end_1', 'short_end_2', 'short_end_1_left', 'short_end_1_right', 'short_end_2_left', 'short_end_2_right'])];
        foreach (['three_point_color', 'key_line_color'] as $color) {
            $rules[$prefix.'visual_settings.'.$color.'_mode'] = ['nullable', Rule::in(['inherit', 'custom'])];
            $rules[$prefix.'visual_settings.'.$color][] = 'required_if:'.$prefix.'visual_settings.'.$color.'_mode,custom';
        }
        $rules[$prefix.'visual_settings.free_throw_inner'] = ['nullable', Rule::in(['solid', 'dashed'])];
        $rules[$prefix.'visual_settings.inner_marking'] = ['nullable', Rule::in(['none', 'rectangle', 'volleyball'])];
        foreach (['length', 'width'] as $dimension) {
            $rules[$prefix.'visual_settings.inner_marking_'.$dimension] = [
                'nullable', 'required_if:'.$prefix.'visual_settings.inner_marking,rectangle,volleyball', 'numeric', 'between:1,200',
            ];
        }

        $entrance = $prefix.'visual_settings.entrance';
        $entranceEnabled = 'required_if:'.$entrance.'.enabled,1,true';
        $rules[$entrance] = ['nullable', 'array:enabled,wall,width_meters,height_meters,position_percent'];
        $rules[$entrance.'.enabled'] = ['required_with:'.$entrance, 'boolean'];
        $rules[$entrance.'.wall'] = ['nullable', $entranceEnabled, Rule::in(self::WALLS)];
        $rules[$entrance.'.width_meters'] = ['nullable', $entranceEnabled, 'numeric', 'between:0.5,6'];
        $rules[$entrance.'.height_meters'] = ['nullable', $entranceEnabled, 'numeric', 'between:0.8,5'];
        $rules[$entrance.'.position_percent'] = ['nullable', $entranceEnabled, 'integer', 'between:0,100'];

        $walls = $prefix.'visual_settings.walls';
        $rules[$walls] = ['nullable', 'array:'.implode(',', self::WALLS)];
        foreach (self::WALLS as $wall) {
            $key = $walls.'.'.$wall;
            $rules[$key] = ['nullable', 'array:mode,bottom_color,top_color,bottom_percent'];
            $rules[$key.'.mode'] = ['required_with:'.$key, Rule::in($wall === 'long_1' ? ['single', 'two'] : ['inherit', 'single', 'two'])];
            $rules[$key.'.bottom_color'] = ['nullable', 'required_if:'.$key.'.mode,single,two', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
            $rules[$key.'.top_color'] = ['nullable', 'required_if:'.$key.'.mode,two', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
            $rules[$key.'.bottom_percent'] = ['nullable', 'required_if:'.$key.'.mode,two', 'integer', 'between:1,99'];
        }

        $banner = $prefix.'visual_settings.banner';
        $enabled = 'required_if:'.$banner.'.mode,text,image';
        $rules[$banner] = ['nullable', 'array:mode,wall,width_meters,height_meters,text,background_mode,background_color,text_color'];
        $rules[$banner.'.mode'] = ['required_with:'.$banner, Rule::in(['none', 'text', 'image'])];
        $rules[$banner.'.wall'] = ['nullable', $enabled, Rule::in(self::WALLS)];
        $rules[$banner.'.width_meters'] = ['nullable', $enabled, 'numeric', 'between:0.1,200'];
        $rules[$banner.'.height_meters'] = ['nullable', $enabled, 'numeric', 'between:0.1,30'];
        $rules[$banner.'.text'] = ['nullable', 'required_if:'.$banner.'.mode,text', 'string', 'max:120'];
        $rules[$banner.'.background_mode'] = ['nullable', Rule::in(['solid', 'transparent'])];
        $rules[$banner.'.background_color'] = ['nullable', 'required_if:'.$banner.'.background_mode,solid', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        $rules[$banner.'.text_color'] = ['nullable', 'required_if:'.$banner.'.mode,text', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];

        $logo = $prefix.'visual_settings.center_logo';
        $rules[$logo] = ['nullable', 'array:enabled,background_mode,background_color,circle_size,logo_scale,rotation_deg,allow_overflow'];
        $rules[$logo.'.enabled'] = ['required_with:'.$logo, 'boolean'];
        $rules[$logo.'.background_mode'] = ['required_if:'.$logo.'.enabled,1', Rule::in(['solid', 'transparent'])];
        $rules[$logo.'.background_color'] = ['nullable', 'required_if:'.$logo.'.background_mode,solid', 'string', 'regex:/\\A#[0-9a-fA-F]{6}\\z/'];
        $rules[$logo.'.circle_size'] = ['required_if:'.$logo.'.enabled,1', 'numeric', 'between:0.5,20'];
        $rules[$logo.'.logo_scale'] = ['required_if:'.$logo.'.enabled,1', 'integer', 'between:25,300'];
        $rules[$logo.'.rotation_deg'] = ['required_if:'.$logo.'.enabled,1', 'integer', 'between:-180,180'];
        $rules[$logo.'.allow_overflow'] = ['required_if:'.$logo.'.enabled,1', 'boolean'];

        return $rules;
    }

    /** Validate again for callers outside the public HTTP form (e.g. backoffice creation). */
    public static function attributes(array $row, int $index): array
    {
        $prefix = "initial_courts.{$index}.";
        $validated = Validator::make(['initial_courts' => [$index => $row]], self::rules($prefix))->validate();
        $data = $validated['initial_courts'][$index] ?? [];
        $visual = array_filter($data['visual_settings'] ?? [], static fn ($value) => $value !== null);
        $ceiling = $data['ceiling_height_meters'] ?? null;

        if (($row['environment'] ?? null) === 'outdoor') {
            if (in_array($visual['mount'] ?? null, ['wall', 'ceiling'], true)) {
                throw ValidationException::withMessages([
                    $prefix.'visual_settings.mount' => 'Для уличного корта выберите стационарную или мобильную стойку.',
                ]);
            }
            // Inapplicable indoor controls may remain in an old client draft.
            $ceiling = null;
            unset($visual['wall_color'], $visual['windows'], $visual['wall_pads'], $visual['walls'], $visual['banner'], $visual['window_sides'], $visual['window_sill'], $visual['window_height']);
        }

        if (isset($visual['window_sides'])) {
            $visual['window_sides'] = array_map(fn ($value) => (bool) $value, $visual['window_sides']);
            $visual['windows'] = in_array(true, $visual['window_sides'], true);
            if ($visual['windows'] && $ceiling !== null && (float) ($visual['window_sill'] ?? 0) + (float) ($visual['window_height'] ?? 1.5) > (float) $ceiling) {
                throw ValidationException::withMessages([$prefix.'visual_settings.window_height' => 'Окна выходят за высоту стены.']);
            }
        }
        if (isset($visual['bench_sides'])) {
            foreach ($visual['bench_sides'] as &$side) {
                $side = ['enabled' => (bool) $side['enabled'], 'count' => (int) $side['count']];
            }
            unset($side);
        }

        foreach (self::COLORS as $key) {
            if (array_key_exists($key, $visual)) {
                $visual[$key] = strtolower($visual[$key]);
            }
        }
        foreach (self::FLAGS as $key) {
            if (array_key_exists($key, $visual)) {
                $visual[$key] = (bool) $visual[$key];
            }
        }

        foreach (['three_point_color', 'key_line_color'] as $color) {
            if (($visual[$color.'_mode'] ?? null) === 'inherit') {
                unset($visual[$color]);
            }
            unset($visual[$color.'_mode']);
        }
        if (in_array($visual['inner_marking'] ?? null, ['rectangle', 'volleyball'], true)) {
            foreach (['length', 'width'] as $dimension) {
                $key = 'inner_marking_'.$dimension;
                if (isset($row[$dimension.'_meters']) && (float) $visual[$key] > (float) $row[$dimension.'_meters']) {
                    throw ValidationException::withMessages([$prefix.'visual_settings.'.$key => 'Внутренняя разметка превышает размеры игровой зоны.']);
                }
                $visual[$key] = (float) $visual[$key];
            }
        } else {
            unset($visual['inner_marking_length'], $visual['inner_marking_width'], $visual['inner_marking_color']);
        }

        if (isset($visual['center_circle'])) {
            $visual['center_fill'] = $visual['center_circle'] === 'filled';
        }

        $entrance = $visual['entrance'] ?? null;
        if (! is_array($entrance) || ! ($entrance['enabled'] ?? false)) {
            unset($visual['entrance']);
        } else {
            $long = str_starts_with($entrance['wall'], 'long_');
            $wallWidth = $row[$long ? 'length_meters' : 'width_meters'] ?? null;
            $wallHeight = ($row['environment'] ?? null) === 'outdoor' ? 2.6 : $ceiling;
            if (is_numeric($wallWidth) && (float) $entrance['width_meters'] > (float) $wallWidth) {
                throw ValidationException::withMessages([$prefix.'visual_settings.entrance.width_meters' => 'Ширина входа превышает длину выбранной стороны.']);
            }
            if (is_numeric($wallHeight) && (float) $entrance['height_meters'] > (float) $wallHeight) {
                throw ValidationException::withMessages([$prefix.'visual_settings.entrance.height_meters' => 'Высота входа превышает высоту стены или ограждения.']);
            }
            $visual['entrance'] = [
                'enabled' => true, 'wall' => $entrance['wall'],
                'width_meters' => (float) $entrance['width_meters'],
                'height_meters' => (float) $entrance['height_meters'],
                'position_percent' => (int) $entrance['position_percent'],
            ];
        }

        if (isset($visual['walls'])) {
            $walls = [];
            foreach ($visual['walls'] as $id => $wall) {
                if (! is_array($wall) || ! isset($wall['mode']) || $wall['mode'] === 'inherit') {
                    continue;
                }
                $walls[$id] = [
                    'mode' => $wall['mode'],
                    'bottom_color' => strtolower($wall['bottom_color']),
                ];
                if ($wall['mode'] === 'two') {
                    $walls[$id]['top_color'] = strtolower($wall['top_color']);
                    $walls[$id]['bottom_percent'] = (int) $wall['bottom_percent'];
                }
            }
            if ($walls === []) {
                unset($visual['walls']);
            } else {
                $visual['walls'] = $walls;
            }
        }

        $banner = $visual['banner'] ?? null;
        if (! is_array($banner) || ! isset($banner['mode']) || $banner['mode'] === 'none') {
            unset($visual['banner']);
        } else {
            $long = str_starts_with($banner['wall'], 'long_');
            $wallWidth = $row[$long ? 'length_meters' : 'width_meters'] ?? null;
            $wallHeight = $ceiling;
            if ($long && $wallHeight !== null && ($visual['window_sides'][$banner['wall']] ?? $visual['windows'] ?? false)) {
                $wallHeight = (float) ($visual['window_sill'] ?? ((float) $wallHeight * .85 - min(1.5, (float) $wallHeight * .25)));
            }
            $errors = [];
            if (is_numeric($wallWidth) && (float) $banner['width_meters'] > (float) $wallWidth) {
                $errors[$prefix.'visual_settings.banner.width_meters'] = 'Ширина баннера превышает длину выбранной стены.';
            }
            if (is_numeric($wallHeight) && (float) $banner['height_meters'] > (float) $wallHeight) {
                $errors[$prefix.'visual_settings.banner.height_meters'] = 'Высота баннера превышает свободную высоту стены.';
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $visual['banner'] = [
                'mode' => $banner['mode'], 'wall' => $banner['wall'],
                'width_meters' => (float) $banner['width_meters'],
                'height_meters' => (float) $banner['height_meters'],
                'background_mode' => $banner['background_mode'] ?? 'solid',
            ];
            if ($visual['banner']['background_mode'] === 'solid') {
                $visual['banner']['background_color'] = strtolower($banner['background_color'] ?? '#ffffff');
            }
            if ($banner['mode'] === 'text') {
                $visual['banner'] += [
                    'text' => trim($banner['text']),
                    'text_color' => strtolower($banner['text_color']),
                ];
            }
        }

        $logo = $visual['center_logo'] ?? null;
        if (! is_array($logo) || ! ($logo['enabled'] ?? false)) {
            unset($visual['center_logo']);
        } else {
            // Validate against known physical dimensions. Preview-only dimensions are not persisted.
            $diameter = (float) $logo['circle_size'];
            $footprint = $diameter * (($logo['allow_overflow'] ?? false) ? max(1, (int) $logo['logo_scale'] / 100) : 1);
            foreach (['length_meters', 'width_meters'] as $dimension) {
                if (isset($row[$dimension]) && $footprint > (float) $row[$dimension]) {
                    throw ValidationException::withMessages([$prefix.'visual_settings.center_logo.circle_size' => 'Размер логотипа превышает размеры игровой зоны.']);
                }
            }
            $visual['center_logo'] = [
                'enabled' => true,
                'background_mode' => $logo['background_mode'],
                'circle_size' => $diameter,
                'logo_scale' => (int) $logo['logo_scale'],
                'rotation_deg' => (int) $logo['rotation_deg'],
                'allow_overflow' => (bool) $logo['allow_overflow'],
            ];
            if ($logo['background_mode'] === 'solid') {
                $visual['center_logo']['background_color'] = strtolower($logo['background_color']);
            }
        }

        return [
            'ceiling_height_meters' => $ceiling,
            'marking_condition' => $data['marking_condition'] ?? null,
            'visual_settings' => $visual === [] ? null : $visual,
        ];
    }
}
