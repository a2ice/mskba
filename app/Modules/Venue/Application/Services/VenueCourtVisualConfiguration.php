<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Identity\Domain\Support\PlayerCharacterAppearanceOptions;
use App\Modules\Venue\Domain\Enums\VenueMarkingConditionEnum;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The persisted court configuration contains facts, not camera state or preview defaults. */
final class VenueCourtVisualConfiguration
{
    private const COLORS = [
        'surface_color', 'line_color', 'key_color', 'center_color', 'mount_color', 'wall_color',
        'three_point_color', 'key_line_color', 'inner_marking_color', 'backboard_target_color', 'seat_color', 'seat_frame_color', 'roll_color',
    ];

    private const FLAGS = ['key_fill', 'center_fill', 'padding', 'windows', 'wall_pads', 'three_point', 'key_marking'];

    public const WALLS = ['long_1', 'long_2', 'end_1', 'end_2'];

    // Same selectable styles and size range as the local game bots.
    public const STATISTIC_MALE_HAIR = ['male_bald','male_buzz','male_short','male_curls'];
    public const STATISTIC_FEMALE_HAIR = ['female_ponytail','female_short','female_bangs'];
    public const STATISTIC_BEARD = ['none','short_beard','full_beard','goatee','mustache'];

    private const HEADWEAR = ['auto', 'none', 'cap', 'santa'];

    // Keep auto in storage. Resolve it only when presenting a scene.
    public static function statisticAppearance(array $table, ?\DateTimeInterface $portalDate = null): array
    {
        $female = ($table['gender'] ?? 'female') !== 'male';
        $headwear = in_array($table['headwear'] ?? null, self::HEADWEAR, true) ? $table['headwear'] : 'auto';
        if ($headwear === 'auto' && $portalDate !== null) {
            $day = (int) $portalDate->format('md');
            $headwear = ($day >= 1215 || $day <= 115) ? 'santa' : 'none';
        }
        $hair = $female ? self::STATISTIC_FEMALE_HAIR : self::STATISTIC_MALE_HAIR;
        return [
            'appearance_fixed' => (bool) ($table['appearance_fixed'] ?? false),
            'face_variant' => max(0, min($female ? 2 : 1, (int) ($table['face_variant'] ?? 0))),
            'shirt_color' => preg_match('/^#[0-9a-fA-F]{6}$/', $table['shirt_color'] ?? '') ? $table['shirt_color'] : null,
            'gender' => $female ? 'female' : 'male',
            'height' => max(140, min(230, (int) ($table['height'] ?? ($female ? 170 : 185)))),
            'weight' => max(45, min(180, (int) ($table['weight'] ?? ($female ? 60 : 79)))),
            'skin_tone' => in_array($table['skin_tone'] ?? null, PlayerCharacterAppearanceOptions::SKIN_TONES, true) ? $table['skin_tone'] : 'warm',
            'hair_color' => in_array($table['hair_color'] ?? null, PlayerCharacterAppearanceOptions::HAIR_COLORS, true) ? $table['hair_color'] : 'dark_brown',
            'headwear' => $headwear,
            ...PlayerCharacterAppearanceOptions::courtWardrobe($table),
            'chest_volume' => in_array($table['chest_volume'] ?? null, ['small','medium','large'], true) ? $table['chest_volume'] : 'medium',
            'hairstyle' => in_array($table['hairstyle'] ?? null, $hair, true) ? $table['hairstyle'] : ($female ? 'female_ponytail' : 'male_short'),
            'facial_hair' => !$female && in_array($table['facial_hair'] ?? null, self::STATISTIC_BEARD, true) ? $table['facial_hair'] : 'none',
        ];
    }

    public static function rules(string $prefix = ''): array
    {
        $keys = [...self::COLORS, ...self::FLAGS, 'guest_minutes', 'mount', 'board', 'net_type', 'walls', 'banner', 'center_logo', 'center_circle', 'bench_position',
            'three_point_color_mode', 'key_line_color_mode', 'free_throw_inner', 'inner_marking', 'inner_marking_length', 'inner_marking_width', 'entrance', 'window_sides', 'window_sill', 'window_height', 'bench_sides', 'seat_type', 'seat_color_mode', 'side_hoops', 'passages', 'scoreboard', 'information_table', 'protection_nets', 'protection_net_settings'];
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
        $rules[$prefix.'visual_settings.seat_type'] = ['nullable', Rule::in(['bench', 'chair', 'roll'])];
        $rules[$prefix.'visual_settings.seat_color_mode'] = ['nullable', Rule::in(['single', 'two'])];
        $rules[$prefix.'visual_settings.side_hoops'] = ['nullable', 'array:long_1,long_2'];
        foreach (['long_1', 'long_2'] as $side) {
            $key = $prefix.'visual_settings.side_hoops.'.$side;
            $rules[$key] = ['nullable', 'array:count,positions'];
            $rules[$key.'.count'] = ['required_with:'.$key, 'integer', 'in:0,2,3'];
            $rules[$key.'.positions'] = ['nullable', 'array:0,1,2'];
            $rules[$key.'.positions.*'] = ['nullable', 'numeric', 'between:0,100'];
        }
        $rules[$prefix.'visual_settings.bench_sides'] = ['nullable', 'array:'.implode(',', self::WALLS)];
        foreach (self::WALLS as $side) {
            $key = $prefix.'visual_settings.bench_sides.'.$side;
            $rules[$key] = ['array:enabled,count,type,chair_count,chair_spacing'];
            $rules[$key.'.enabled'] = ['required_with:'.$key, 'boolean'];
            $rules[$key.'.count'] = ['required_with:'.$key, 'integer', 'in:1,2'];
            $rules[$key.'.type'] = ['nullable', Rule::in(['inherit', 'bench', 'chair', 'roll'])];
            $rules[$key.'.chair_count'] = ['nullable', 'integer', 'between:1,5'];
            $rules[$key.'.chair_spacing'] = ['nullable', 'numeric', 'between:0.10,1.00'];
        }

        $rules[$prefix.'visual_settings.protection_nets'] = ['nullable', 'array:end_1,end_2'];
        $rules[$prefix.'visual_settings.protection_net_settings'] = ['nullable', 'array:end_1,end_2'];
        foreach (['end_1', 'end_2'] as $side) {
            $rules[$prefix.'visual_settings.protection_nets.'.$side] = ['boolean'];
            $key = $prefix.'visual_settings.protection_net_settings.'.$side;
            $rules[$key] = ['nullable', 'array:color,bottom_meters,width_percent,height_meters,position_percent'];
            $rules[$key.'.color'] = ['nullable', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
            $rules[$key.'.bottom_meters'] = ['nullable', 'numeric', 'between:1.5,29'];
            $rules[$key.'.width_percent'] = ['nullable', 'numeric', 'between:10,100'];
            $rules[$key.'.height_meters'] = ['nullable', 'numeric', 'between:0.5,30'];
            $rules[$key.'.position_percent'] = ['nullable', 'numeric', 'between:0,100'];
        }

        $rules[$prefix.'visual_settings.center_circle'] = ['nullable', Rule::in(['none', 'outline', 'filled'])];
        $rules[$prefix.'visual_settings.bench_position'] = ['nullable', Rule::in(['long', 'short', 'both', 'short_end_1', 'short_end_2', 'short_end_1_left', 'short_end_1_right', 'short_end_2_left', 'short_end_2_right'])];
        foreach (['three_point_color', 'key_line_color'] as $color) {
            $rules[$prefix.'visual_settings.'.$color.'_mode'] = ['nullable', Rule::in(['inherit', 'custom'])];
            $rules[$prefix.'visual_settings.'.$color][] = 'required_if:'.$prefix.'visual_settings.'.$color.'_mode,custom';
        }
        $rules[$prefix.'visual_settings.guest_minutes'] = ['nullable', 'numeric', 'between:0.5,5'];
        $rules[$prefix.'visual_settings.free_throw_inner'] = ['nullable', Rule::in(['solid', 'dashed'])];
        $rules[$prefix.'visual_settings.inner_marking'] = ['nullable', Rule::in(['none', 'rectangle', 'volleyball'])];
        foreach (['length', 'width'] as $dimension) {
            $rules[$prefix.'visual_settings.inner_marking_'.$dimension] = [
                'nullable', 'required_if:'.$prefix.'visual_settings.inner_marking,rectangle,volleyball', 'numeric', 'between:1,200',
            ];
        }

        $entrance = $prefix.'visual_settings.entrance';
        $entranceEnabled = 'required_if:'.$entrance.'.enabled,1,true';
        $rules[$entrance] = ['nullable', 'array:enabled,wall,width_meters,height_meters,position_percent,has_door,door_color,sign_mode,sign_icon,sign_text,sign_font_size,adjacent,door_swing'];
        $rules += CourtAdjacentArea::rules($entrance.'.adjacent');
        $rules[$entrance.'.door_swing'] = ['nullable', Rule::in(['auto','inward','outward'])];
        $rules[$entrance.'.enabled'] = ['required_with:'.$entrance, 'boolean'];
        $rules[$entrance.'.wall'] = ['nullable', $entranceEnabled, Rule::in(self::WALLS)];
        $rules[$entrance.'.width_meters'] = ['nullable', $entranceEnabled, 'numeric', 'between:0.5,6'];
        $rules[$entrance.'.height_meters'] = ['nullable', $entranceEnabled, 'numeric', 'between:0.8,5'];
        $rules[$entrance.'.position_percent'] = ['nullable', $entranceEnabled, 'integer', 'between:0,100'];

        $rules[$entrance.'.has_door'] = ['nullable', 'boolean'];
        $rules[$entrance.'.door_color'] = ['nullable', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        $rules[$entrance.'.sign_mode'] = ['nullable', Rule::in(['none', 'icon', 'text', 'both', 'hours'])];
        $rules[$entrance.'.sign_icon'] = ['nullable', Rule::in(['entrance', 'exit', 'passage', 'men', 'women', 'locker', 'toilet', 'storage', 'schedule', 'info'])];
        $rules[$entrance.'.sign_text'] = ['nullable', 'string', 'max:500'];
        $rules[$entrance.'.sign_font_size'] = ['nullable', 'integer', 'between:12,72'];

        $passages = $prefix.'visual_settings.passages';
        $rules[$passages] = ['nullable', 'array', 'max:8'];
        $key = $passages.'.*';
        $rules[$key] = ['array:type,wall,width_meters,height_meters,position_percent,has_door,door_color,target_court_id,sign_mode,sign_icon,sign_text,sign_font_size,adjacent,door_swing'];
        $rules += CourtAdjacentArea::rules($key.'.adjacent');
        $rules[$key.'.door_swing'] = ['nullable', Rule::in(['auto','inward','outward'])];
        $rules[$key.'.type'] = ['required', Rule::in(['none','exit','passage','locker_men','locker_women','locker_shared','toilet','storage'])];
        $rules[$key.'.wall'] = ['nullable', Rule::in(self::WALLS)];
        $rules[$key.'.width_meters'] = ['nullable', 'numeric', 'between:0.5,6'];
        $rules[$key.'.height_meters'] = ['nullable', 'numeric', 'between:0.8,5'];
        $rules[$key.'.position_percent'] = ['nullable', 'numeric', 'between:0,100'];
        $rules[$key.'.has_door'] = ['nullable', 'boolean'];
        $rules[$key.'.door_color'] = ['nullable', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        $rules[$key.'.target_court_id'] = ['nullable', 'integer', 'min:1'];
        $rules[$key.'.sign_mode'] = ['nullable', Rule::in(['none','icon','text','both','hours'])];
        $rules[$key.'.sign_icon'] = ['nullable', Rule::in(['entrance','exit','passage','men','women','locker','toilet','storage','schedule','info'])];
        $rules[$key.'.sign_text'] = ['nullable', 'string', 'max:500'];
        $rules[$key.'.sign_font_size'] = ['nullable', 'integer', 'between:12,72'];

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

        $table = $prefix.'visual_settings.information_table';
        $rules[$table] = ['nullable', 'array:enabled,wall,position_percent,statistic,appearance_fixed,face_variant,shirt_color,gender,height,weight,skin_tone,hair_color,hairstyle,headwear,court_color,court_top,court_shirt,court_number,court_shorts,chest_volume,facial_hair,context,advertising_text,flyer_mode,flyer_event_id,flyer_title,flyer_text'];
        $rules[$table.'.enabled'] = ['required_with:'.$table, 'boolean'];
        $rules[$table.'.wall'] = ['nullable', 'required_if:'.$table.'.enabled,1', Rule::in(self::WALLS)];
        $rules[$table.'.position_percent'] = ['nullable', 'numeric', 'between:0,100'];
        $rules[$table.'.statistic'] = ['nullable', 'boolean'];
        $rules[$table.'.appearance_fixed'] = ['nullable', 'boolean'];
        $rules[$table.'.face_variant'] = ['nullable', 'integer', 'between:0,2'];
        $rules[$table.'.shirt_color'] = ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'];
        $rules[$table.'.gender'] = ['nullable', Rule::in(['female','male'])];
        $rules[$table.'.height'] = ['nullable', 'integer', 'between:140,230'];
        $rules[$table.'.weight'] = ['nullable', 'integer', 'between:45,180'];
        $rules[$table.'.skin_tone'] = ['nullable', Rule::in(PlayerCharacterAppearanceOptions::SKIN_TONES)];
        $rules[$table.'.hair_color'] = ['nullable', Rule::in(PlayerCharacterAppearanceOptions::HAIR_COLORS)];
        $rules += PlayerCharacterAppearanceOptions::courtWardrobeRules($table.'.');
        $rules[$table.'.chest_volume'] = ['nullable','in:small,medium,large'];
        $rules[$table.'.headwear'] = ['nullable', Rule::in(self::HEADWEAR)];
        $rules[$table.'.hairstyle'] = ['nullable', Rule::in([...self::STATISTIC_MALE_HAIR, ...self::STATISTIC_FEMALE_HAIR])];
        $rules[$table.'.facial_hair'] = ['nullable', Rule::in(self::STATISTIC_BEARD)];
        $rules[$table.'.context'] = ['nullable', Rule::in(['event','advertising'])];
        $rules[$table.'.advertising_text'] = ['nullable','string','max:1000'];
        $rules[$table.'.flyer_mode'] = ['nullable', Rule::in(['none','events','text'])];
        $rules[$table.'.flyer_event_id'] = ['nullable','integer','min:1'];
        $rules[$table.'.flyer_title'] = ['nullable','required_if:'.$table.'.flyer_mode,text','string','max:100'];
        $rules[$table.'.flyer_text'] = ['nullable','string','max:1200'];
        $banner = $prefix.'visual_settings.banner';
        $enabled = 'required_if:'.$banner.'.mode,text,image,event';
        $rules[$banner] = ['nullable', 'array:mode,wall,width_meters,height_meters,bottom_meters,text,background_mode,background_color,text_color,event_id'];
        $rules[$banner.'.mode'] = ['required_with:'.$banner, Rule::in(['none', 'text', 'image', 'event'])];
        $rules[$banner.'.wall'] = ['nullable', $enabled, Rule::in(self::WALLS)];
        $rules[$banner.'.width_meters'] = ['nullable', $enabled, 'numeric', 'between:0.1,200'];
        $rules[$banner.'.height_meters'] = ['nullable', $enabled, 'numeric', 'between:0.1,30'];
        $rules[$banner.'.bottom_meters'] = ['nullable', 'numeric', 'between:0,30'];
        $rules[$banner.'.text'] = ['nullable', 'required_if:'.$banner.'.mode,text', 'string', 'max:120'];
        $rules[$banner.'.background_mode'] = ['nullable', Rule::in(['solid', 'transparent'])];
        $rules[$banner.'.background_color'] = ['nullable', 'required_if:'.$banner.'.background_mode,solid', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        $rules[$banner.'.event_id'] = ['nullable', 'integer', 'min:1'];
        $rules[$banner.'.text_color'] = ['nullable', 'required_if:'.$banner.'.mode,text', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];

        $scoreboard = $prefix.'visual_settings.scoreboard';
        $scoreboardEnabled = 'required_if:'.$scoreboard.'.enabled,1,true';
        $rules[$scoreboard] = ['nullable', 'array:enabled,wall,width_meters,height_meters,bottom_meters,position_percent'];
        $rules[$scoreboard.'.enabled'] = ['required_with:'.$scoreboard, 'boolean'];
        $rules[$scoreboard.'.wall'] = ['nullable', $scoreboardEnabled, Rule::in(self::WALLS)];
        $rules[$scoreboard.'.width_meters'] = ['nullable', $scoreboardEnabled, 'numeric', 'between:0.3,20'];
        $rules[$scoreboard.'.height_meters'] = ['nullable', $scoreboardEnabled, 'numeric', 'between:0.2,10'];
        $rules[$scoreboard.'.bottom_meters'] = ['nullable', $scoreboardEnabled, 'numeric', 'between:0,30'];
        $rules[$scoreboard.'.position_percent'] = ['nullable', $scoreboardEnabled, 'numeric', 'between:0,100'];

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
            unset($visual['wall_color'], $visual['windows'], $visual['wall_pads'], $visual['walls'], $visual['banner'], $visual['window_sides'], $visual['window_sill'], $visual['window_height'], $visual['side_hoops'], $visual['passages'], $visual['scoreboard'], $visual['information_table'], $visual['protection_nets'], $visual['protection_net_settings']);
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
                $type = $side['type'] ?? null;
                $chairs = $side['chair_count'] ?? null;
                $spacing = $side['chair_spacing'] ?? null;
                $side = ['enabled' => (bool) $side['enabled'], 'count' => (int) $side['count']];
                if ($chairs !== null) $side['chair_count'] = (int) $chairs;
                if ($spacing !== null) $side['chair_spacing'] = (float) $spacing;
                if (in_array($type, ['bench', 'chair', 'roll'], true)) $side['type'] = $type;
            }
            unset($side);
        }

        if (isset($visual['protection_nets'])) {
            $visual['protection_nets'] = array_map(fn ($value) => (bool) $value, $visual['protection_nets']);
        }
        if (isset($visual['protection_net_settings'])) {
            foreach ($visual['protection_net_settings'] as $side => $setting) {
                if (! is_array($setting)) {
                    unset($visual['protection_net_settings'][$side]);
                    continue;
                }
                $clean = [];
                if (isset($setting['color'])) $clean['color'] = strtolower($setting['color']);
                foreach (['bottom_meters', 'width_percent', 'height_meters', 'position_percent'] as $field) {
                    if (isset($setting[$field])) $clean[$field] = (float) $setting[$field];
                }
                if (($visual['protection_nets'][$side] ?? false) && $ceiling !== null) {
                    $bottom = $clean['bottom_meters'] ?? 2.5;
                    if ($bottom + ($clean['height_meters'] ?? .5) > (float) $ceiling + 1e-8) {
                        throw ValidationException::withMessages([$prefix.'visual_settings.protection_net_settings.'.$side.'.height_meters' => 'Защитная сетка выходит за высоту зала.']);
                    }
                }
                $visual['protection_net_settings'][$side] = $clean;
            }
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
                'has_door' => (bool) ($entrance['has_door'] ?? true),
                ...(!empty($entrance['door_color']) ? ['door_color' => strtolower($entrance['door_color'])] : []),
                'sign_mode' => $entrance['sign_mode'] ?? 'none',
                'sign_icon' => $entrance['sign_icon'] ?? 'info',
                'sign_text' => $entrance['sign_text'] ?? '',
                'sign_font_size' => (int) ($entrance['sign_font_size'] ?? 28),
                ...(!empty($entrance['door_swing']) && $entrance['door_swing'] !== 'auto' ? ['door_swing' => $entrance['door_swing']] : []),
                ...(($adjacent = CourtAdjacentArea::attributes($entrance['adjacent'] ?? null, ($row['environment'] ?? null) !== 'outdoor')) !== null ? ['adjacent' => $adjacent] : []),
            ];
        }

        if (isset($visual['passages'])) {
            $passages = [];
            foreach ($visual['passages'] as $index => $passage) {
                if (($passage['type'] ?? 'none') === 'none') continue;
                $key = $prefix.'visual_settings.passages.'.$index;
                $wall = $passage['wall'] ?? 'long_1';
                $width = (float) ($passage['width_meters'] ?? 1.2);
                $height = (float) ($passage['height_meters'] ?? 2.1);
                $span = $row[str_starts_with($wall, 'long_') ? 'length_meters' : 'width_meters'] ?? null;
                if (is_numeric($span) && $width > (float) $span) {
                    throw ValidationException::withMessages([$key.'.width_meters' => 'Ширина проёма превышает длину стены.']);
                }
                if ($ceiling !== null && $height > (float) $ceiling) {
                    throw ValidationException::withMessages([$key.'.height_meters' => 'Проём выше потолка.']);
                }
                if ($passage['type'] === 'passage' && empty($passage['target_court_id'])) {
                    throw ValidationException::withMessages([$key.'.target_court_id' => 'Выберите соседний зал.']);
                }
                $passages[] = [
                    'type' => $passage['type'], 'wall' => $wall, 'width_meters' => $width, 'height_meters' => $height,
                    'position_percent' => (float) ($passage['position_percent'] ?? 50),
                    'has_door' => (bool) ($passage['has_door'] ?? true),
                    ...(!empty($passage['door_color']) ? ['door_color' => strtolower($passage['door_color'])] : []),
                    'target_court_id' => $passage['type'] === 'passage' ? (int) $passage['target_court_id'] : null,
                    'sign_mode' => $passage['sign_mode'] ?? 'none', 'sign_icon' => $passage['sign_icon'] ?? 'info',
                    'sign_text' => $passage['sign_text'] ?? '', 'sign_font_size' => (int) ($passage['sign_font_size'] ?? 28),
                    ...(!empty($passage['door_swing']) && $passage['door_swing'] !== 'auto' ? ['door_swing' => $passage['door_swing']] : []),
                    ...(in_array($passage['type'], ['exit','passage'], true) && ($adjacent = CourtAdjacentArea::attributes($passage['adjacent'] ?? null, true)) !== null ? ['adjacent' => $adjacent] : []),
                ];
            }
            if ($passages === []) unset($visual['passages']); else $visual['passages'] = $passages;
        }

        // The wall has no per-side door count limit. Only the physical span matters.
        $openings = array_merge(isset($visual['entrance']) ? [$visual['entrance']] : [], $visual['passages'] ?? []);
        foreach (self::WALLS as $wall) {
            $onWall = array_values(array_filter($openings, fn ($opening) => ($opening['wall'] ?? null) === $wall));
            $span = $row[str_starts_with($wall, 'long_') ? 'length_meters' : 'width_meters'] ?? null;
            if ($onWall && is_numeric($span) && array_sum(array_column($onWall, 'width_meters')) + max(0, count($onWall)-1)*.12 > (float) $span + (($row['environment'] ?? null) === 'outdoor' ? -.2 : .8) + 1e-6) {
                throw ValidationException::withMessages([$prefix.'visual_settings.passages' => 'На выбранной стене не помещаются все проёмы. Уменьшите их ширину или измените стену.']);
            }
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
            if (isset($banner['bottom_meters']) && is_numeric($wallHeight) && (float)$banner['bottom_meters'] + (float)$banner['height_meters'] > (float)$wallHeight + 1e-6) {
                $errors[$prefix.'visual_settings.banner.bottom_meters'] = 'Верхний край баннера выше свободной части стены.';
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $visual['banner'] = [
                'mode' => $banner['mode'], 'wall' => $banner['wall'],
                'width_meters' => (float) $banner['width_meters'],
                'height_meters' => (float) $banner['height_meters'],
                'background_mode' => $banner['background_mode'] ?? 'solid',
                ...(isset($banner['bottom_meters']) ? ['bottom_meters' => (float)$banner['bottom_meters']] : []),
            ];
            if ($visual['banner']['background_mode'] === 'solid') {
                $visual['banner']['background_color'] = strtolower($banner['background_color'] ?? '#ffffff');
            }
            if ($banner['mode'] === 'event') {
                $visual['banner']['event_id'] = isset($banner['event_id']) ? (int) $banner['event_id'] : null;
                $visual['banner']['text_color'] = strtolower($banner['text_color'] ?? '#18212b');
            }
            if ($banner['mode'] === 'text') {
                $visual['banner'] += [
                    'text' => trim($banner['text']),
                    'text_color' => strtolower($banner['text_color']),
                ];
            }
        }

        $table = $visual['information_table'] ?? null;
        if (!is_array($table) || !($table['enabled'] ?? false)) {
            unset($visual['information_table']);
        } else {
            $visual['information_table'] = [
                'enabled' => true, 'wall' => $table['wall'],
                'position_percent' => (float) ($table['position_percent'] ?? 50),
                'statistic' => (bool) ($table['statistic'] ?? false),
                ...self::statisticAppearance($table),
                'context' => $table['context'] ?? 'event',
                'advertising_text' => trim($table['advertising_text'] ?? ''),
                'flyer_mode' => $table['flyer_mode'] ?? 'none',
                'flyer_event_id' => isset($table['flyer_event_id']) ? (int) $table['flyer_event_id'] : null,
                'flyer_title' => trim($table['flyer_title'] ?? ''),
                'flyer_text' => trim($table['flyer_text'] ?? ''),
            ];
        }

        $scoreboard = $visual['scoreboard'] ?? null;
        if (!is_array($scoreboard) || !($scoreboard['enabled'] ?? false)) {
            unset($visual['scoreboard']);
        } else {
            $long = str_starts_with($scoreboard['wall'], 'long_');
            $span = $row[$long ? 'length_meters' : 'width_meters'] ?? null;
            $wallHeight = $ceiling;
            if ($long && $wallHeight !== null && ($visual['window_sides'][$scoreboard['wall']] ?? $visual['windows'] ?? false)) {
                $wallHeight = (float) ($visual['window_sill'] ?? ((float)$wallHeight * .85 - min(1.5, (float)$wallHeight * .25)));
            }
            if ((is_numeric($span) && (float)$scoreboard['width_meters'] > (float)$span)
                || (is_numeric($wallHeight) && (float)$scoreboard['bottom_meters'] + (float)$scoreboard['height_meters'] > (float)$wallHeight + 1e-6)) {
                throw ValidationException::withMessages([$prefix.'visual_settings.scoreboard.bottom_meters' => 'Табло выходит за свободную часть стены.']);
            }
            $visual['scoreboard'] = [
                'enabled'=>true, 'wall'=>$scoreboard['wall'], 'width_meters'=>(float)$scoreboard['width_meters'],
                'height_meters'=>(float)$scoreboard['height_meters'], 'bottom_meters'=>(float)$scoreboard['bottom_meters'],
                'position_percent'=>(float)$scoreboard['position_percent'],
            ];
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
