<?php

namespace App\Modules\Identity\Domain\Support;

final class PlayerCharacterAppearanceOptions
{
    public const VERSION = 6;

    public const GENDERS = ['male', 'female'];

    public const RENDER_MODES = ['2d', '3d'];

    /** Visual description, not a diagnosis or a computed BMI category. */
    public const ADIPOSITY_LEVELS = ['low', 'average', 'elevated', 'pronounced'];

    public static function adiposityLabel(string $value): string
    {
        return match ($value) {
            'low' => 'Низкая',
            'average' => 'Обычная',
            'elevated' => 'Повышенная',
            'pronounced' => 'Выраженная',
            default => 'Обычная',
        };
    }

    public const CHEST_VOLUMES = [
        'small',
        'medium',
        'large',
        'full',
    ];

    public const SKIN_TONES = [
        'porcelain',
        'light',
        'warm',
        'tan',
        'brown',
        'deep',
    ];

    public const HAIR_COLORS = [
        'black',
        'dark_brown',
        'brown',
        'blond',
        'ginger',
        'gray',
    ];

    public const MALE_HAIRSTYLES = [
        'male_bald',
        'male_buzz',
        'male_fade',
        'male_short',
        'male_curls',
    ];

    public const FEMALE_HAIRSTYLES = [
        'female_ponytail',
        'female_bob',
        'female_long',
        'female_curls',
        'female_braids',
    ];

    public const FACIAL_HAIR = [
        'none',
        'stubble',
        'mustache',
        'goatee',
        'short_beard',
        'full_beard',
    ];

    // Court-only wardrobe. Does not modify a saved kit or avatar generation.
    public const COURT_WARDROBE = [
        'court_color' => ['Цвет формы', ['original'=>'Исходный', 'street_black'=>'Чёрная', 'mskba_light'=>'Светлая', 'city_night'=>'Фиолетовая', 'burgundy'=>'Бордовая', 'teal'=>'Бирюзовая']],
        'court_top' => ['Верх', ['jersey'=>'Майка', 'regular'=>'Обычная футболка', 'loose'=>'Свободная футболка', 'under'=>'Футболка под майкой']],
        'court_shirt' => ['Цвет футболки', ['white'=>'Белая', 'black'=>'Чёрная']],
        'court_number' => ['Номер на майке', ['auto'=>'Как на форме', 'show'=>'С номером', 'hide'=>'Без номера']],
        'court_shorts' => ['Шорты', ['standard'=>'Обычные', 'long'=>'Удлинённые (+15%)']],
    ];

    public static function courtWardrobe(array $values): array
    {
        $result = [];
        foreach (self::COURT_WARDROBE as $key => [, $choices]) {
            $value = $values[$key] ?? null;
            $result[$key] = is_string($value) && isset($choices[$value]) ? $value : array_key_first($choices);
        }
        return $result;
    }

    public static function courtWardrobeRules(string $prefix = ''): array
    {
        $rules = [];
        foreach (self::COURT_WARDROBE as $key => [, $choices]) {
            $rules[$prefix.$key] = ['sometimes', 'string', 'in:'.implode(',', array_keys($choices))];
        }
        return $rules;
    }

    public const UNIFORM_KITS = [
        'mskba_home',
        'mskba_light',
        'street_black',
        'city_night',
    ];

    public const SHOES = [
        'white',
        'black',
        'gray',
        'blue',
        'red',
        'green',
        'orange',
        'yellow',
        'multicolor',
    ];

    /** UI labels share the same keys as the validated character options. */
    public static function shoeLabels(): array
    {
        return [
            'white' => 'Белые',
            'black' => 'Чёрные',
            'gray' => 'Серые',
            'blue' => 'Синие',
            'red' => 'Красные',
            'green' => 'Зелёные',
            'orange' => 'Оранжевые',
            'yellow' => 'Жёлтые',
            'multicolor' => 'Разноцветные',
        ];
    }

    public const ATTRIBUTES = [
        'elbow_left',
        'elbow_right',
        'wristband_left',
        'wristband_right',
        'knee_left',
        'knee_right',
        'headband',
    ];

    /**
     * @param array<int, string> $attributes
     * @return array<int, string>
     */
    public static function normalizeAttributes(array $attributes): array
    {
        $expanded = [];

        foreach ($attributes as $attribute) {
            if ($attribute === 'elbow_both') {
                $expanded[] = 'elbow_left';
                $expanded[] = 'elbow_right';
                continue;
            }

            if ($attribute === 'wristbands') {
                $expanded[] = 'wristband_left';
                $expanded[] = 'wristband_right';
                continue;
            }

            if ($attribute === 'knee_pads') {
                $expanded[] = 'knee_left';
                $expanded[] = 'knee_right';
                continue;
            }

            $expanded[] = $attribute;
        }

        return array_values(array_unique(array_intersect(self::ATTRIBUTES, $expanded)));
    }

    public static function normalizeGender(?string $gender): string
    {
        return in_array($gender, self::GENDERS, true) ? $gender : 'male';
    }

    /**
     * @return array<int, string>
     */
    public static function hairstylesForGender(string $gender): array
    {
        return self::normalizeGender($gender) === 'female'
            ? self::FEMALE_HAIRSTYLES
            : self::MALE_HAIRSTYLES;
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(string $gender = 'male'): array
    {
        $gender = self::normalizeGender($gender);

        return [
            'version' => self::VERSION,
            'gender' => $gender,
            'skin_tone' => 'warm',
            'hairstyle' => $gender === 'female' ? 'female_ponytail' : 'male_fade',
            'hair_color' => 'dark_brown',
            'facial_hair' => 'none',
            'uniform_kit' => 'mskba_home',
            'shoes' => 'white',
            'attributes' => [],
            'chest_volume' => $gender === 'female' ? 'medium' : null,
            'adiposity' => 'average',
        ];
    }
}
