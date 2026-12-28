<?php

namespace App\Modules\Venue\Application\Services;

use Illuminate\Validation\Rule;

/** Bounded, per-opening visual surroundings. Existing visual_settings JSON is the storage. */
final class CourtAdjacentArea
{
    public const MODES = ['room', 'outdoor', 'none'];
    public const FENCE_POSITIONS = ['front', 'left', 'right', 'sides', 'three_sides'];

    public static function rules(string $key): array
    {
        return [
            $key => ['nullable', 'array:mode,show_overview,fence_enabled,fence_offset_meters,fence_height_meters,fence_position'],
            $key.'.mode' => ['nullable', Rule::in(self::MODES)],
            $key.'.show_overview' => ['nullable', 'boolean'],
            $key.'.fence_enabled' => ['nullable', 'boolean'],
            $key.'.fence_offset_meters' => ['nullable', 'numeric', 'between:2,12'],
            $key.'.fence_height_meters' => ['nullable', 'numeric', 'between:2,3'],
            $key.'.fence_position' => ['nullable', Rule::in(self::FENCE_POSITIONS)],
        ];
    }

    /** Absent data stays absent; no migration or rewriting existing court rows. */
    public static function attributes(mixed $value, bool $indoor): ?array
    {
        if (! is_array($value) || $value === []) {
            return null;
        }
        $mode = $value['mode'] ?? ($indoor ? 'room' : 'outdoor');
        if (! in_array($mode, self::MODES, true)) {
            $mode = $indoor ? 'room' : 'outdoor';
        }
        $out = ['mode' => $mode, 'show_overview' => $mode !== 'none' && (bool) ($value['show_overview'] ?? false)];
        if ($mode === 'outdoor') {
            $out += [
                'fence_enabled' => (bool) ($value['fence_enabled'] ?? true),
                'fence_offset_meters' => self::bounded($value['fence_offset_meters'] ?? null, 4, 2, 12),
                'fence_height_meters' => self::bounded($value['fence_height_meters'] ?? null, 2.5, 2, 3),
                'fence_position' => in_array($value['fence_position'] ?? null, self::FENCE_POSITIONS, true) ? $value['fence_position'] : 'front',
            ];
        }
        return $out;
    }

    /** One public projection for the saved editor state; room geometry is not a new hall. */
    public static function scene(mixed $value, bool $indoor): array
    {
        $s = self::attributes($value, $indoor) ?? ['mode' => $indoor ? 'room' : 'outdoor', 'show_overview' => false];
        $mode = $s['mode'];
        return [
            'mode' => $mode,
            'showOverview' => (bool) $s['show_overview'],
            'fence' => $mode === 'outdoor' && (bool) ($s['fence_enabled'] ?? true),
            'fenceOffset' => (float) ($s['fence_offset_meters'] ?? 4),
            'fenceHeight' => (float) ($s['fence_height_meters'] ?? 2.5),
            'fencePosition' => $s['fence_position'] ?? 'front',
        ];
    }

    private static function bounded(mixed $value, float $default, float $min, float $max): float
    {
        return is_numeric($value) && is_finite((float) $value) ? max($min, min($max, (float) $value)) : $default;
    }
}
