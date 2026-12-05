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
    ];

    private const FLAGS = ['key_fill', 'center_fill', 'padding', 'windows', 'wall_pads'];

    public static function rules(string $prefix = ''): array
    {
        $keys = [...self::COLORS, ...self::FLAGS, 'mount', 'board'];
        $rules = [
            $prefix.'ceiling_height_meters' => ['nullable', 'numeric', 'between:2,30'],
            $prefix.'marking_condition' => ['nullable', Rule::enum(VenueMarkingConditionEnum::class)],
            $prefix.'visual_settings' => ['nullable', 'array:'.implode(',', $keys)],
            $prefix.'visual_settings.mount' => ['nullable', Rule::in(['fixed', 'mobile', 'ceiling', 'wall'])],
            $prefix.'visual_settings.board' => ['nullable', Rule::in(['glass', 'opaque'])],
        ];

        foreach (self::COLORS as $key) {
            $rules[$prefix.'visual_settings.'.$key] = ['nullable', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        }
        foreach (self::FLAGS as $key) {
            $rules[$prefix.'visual_settings.'.$key] = ['nullable', 'boolean'];
        }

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
            unset($visual['wall_color'], $visual['windows'], $visual['wall_pads']);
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

        return [
            'ceiling_height_meters' => $ceiling,
            'marking_condition' => $data['marking_condition'] ?? null,
            'visual_settings' => $visual === [] ? null : $visual,
        ];
    }
}
