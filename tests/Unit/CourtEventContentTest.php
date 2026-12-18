<?php

namespace Tests\Unit;

use App\Modules\Venue\Application\Services\CourtEventContent;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CourtEventContentTest extends TestCase
{
    public function test_content_contains_real_event_title_time_and_optional_court(): void
    {
        $item = CourtEventContent::format(3, ' Тренировка ', new DateTimeImmutable('2026-12-20 18:00:00+03:00'), new DateTimeImmutable('2026-12-20 20:00:00+03:00'), 'Зал 2');
        self::assertSame(['20 декабря 2026 года · 18:00–20:00', '20 дек. 2026 · 18:00–20:00', '20 декабря · 18:00–20:00', '20 дек. · 18:00–20:00'], $item['timeVariants']);
        unset($item['timeVariants']);
        self::assertSame(['id'=>3, 'title'=>'Тренировка', 'time'=>'20 дек. 2026 · 18:00–20:00', 'court'=>'Зал 2'], $item);
    }

    public function test_midnight_and_unknown_court(): void
    {
        $item = CourtEventContent::format(4, 'Игра', new DateTimeImmutable('2026-12-20 23:00:00+03:00'), new DateTimeImmutable('2026-12-21 01:00:00+03:00'), null);
        self::assertSame('20 дек. 2026 · 23:00–21 дек. 2026 01:00', $item['time']);
        self::assertNull($item['court']);
    }

    public function test_select_does_not_replace_unavailable_explicit_event(): void
    {
        $items = [['id'=>7], ['id'=>8]];
        self::assertSame($items[0], CourtEventContent::select($items));
        self::assertSame($items[1], CourtEventContent::select($items, 8));
        self::assertNull(CourtEventContent::select($items, 9));
        self::assertNull(CourtEventContent::select([]));
    }
}
