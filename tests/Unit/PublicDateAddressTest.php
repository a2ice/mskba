<?php

namespace Tests\Unit;

use App\Modules\Location\Application\Services\AddressDisplayFormatter;
use App\Support\PublicDate;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class PublicDateAddressTest extends TestCase
{
    public function test_city_starts_display_address_and_partial_records_keep_building(): void
    {
        $format = new AddressDisplayFormatter();
        $raw = '127644, Россия, Москва, Лобненская улица, 13к2';
        self::assertSame('Москва, Лобненская улица, 13к2', $format->format($raw));
        self::assertSame('Москва, Лобненская улица, 13к2', $format->format($raw, 'Москва'));
        self::assertSame('Химки, Лесная, 2', $format->format('Россия, Московская область, г. Химки, Лесная, 2'));
        self::assertSame('Казань, Баумана, 8', $format->format(null, 'Казань', 'Баумана', '8'));
        self::assertNull($format->format(null));
    }

    public function test_compact_date_preserves_original_timezone(): void
    {
        $date = new DateTimeImmutable('2026-12-01 01:45:00+03:00');
        self::assertSame(['1 декабря 2026 года', '1 дек. 2026', '1 декабря', '1 дек.'], PublicDate::variants($date));
        self::assertSame('1 дек. 01:45', str_replace("\u{00A0}", ' ', PublicDate::label($date, ' H:i', true)));
    }
}
