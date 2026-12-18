<?php

namespace App\Support;

use DateTimeInterface;

final class PublicDate
{
    private const MONTHS = [
        1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
        'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря',
    ];

    private const SHORT = [
        1 => 'янв.', 'февр.', 'мар.', 'апр.', 'мая', 'июн.',
        'июл.', 'авг.', 'сент.', 'окт.', 'нояб.', 'дек.',
    ];

    public static function variants(DateTimeInterface $date): array
    {
        $month = (int) $date->format('n');
        $full = $date->format('j ').self::MONTHS[$month];
        $short = $date->format('j ').self::SHORT[$month];
        $year = $date->format(' Y');

        return [$full.$year.' года', $short.$year, $full, $short];
    }

    public static function label(?DateTimeInterface $date, string $suffix = '', bool $compact = false): ?string
    {
        if (! $date) {
            return null;
        }

        $label = self::variants($date)[$compact ? 3 : ($suffix === '' ? 0 : 1)];

        return str_replace(' ', "\u{00A0}", $label.$date->format($suffix));
    }
}
