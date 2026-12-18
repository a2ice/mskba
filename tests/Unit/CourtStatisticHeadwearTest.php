<?php

namespace Tests\Unit;

use App\Modules\Venue\Application\Services\VenueCourtVisualConfiguration as Visual;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CourtStatisticHeadwearTest extends TestCase
{
    public function test_auto_is_persisted_and_resolves_on_both_sides_of_new_year(): void
    {
        self::assertSame('auto', Visual::statisticAppearance([])['headwear']);
        foreach ([
            '2026-12-14 23:59:59' => 'none',
            '2026-12-15 00:00:00' => 'santa',
            '2026-12-31 23:59:59' => 'santa',
            '2027-01-01 00:00:00' => 'santa',
            '2027-01-15 23:59:59' => 'santa',
            '2027-01-16 00:00:00' => 'none',
            '2027-07-14 12:00:00' => 'none',
        ] as $time => $expected) {
            $date = new DateTimeImmutable($time.' Europe/Moscow');
            foreach ([[], ['headwear' => 'auto']] as $settings) {
                self::assertSame($expected, Visual::statisticAppearance($settings, $date)['headwear']);
            }
            foreach (['cap', 'santa', 'none'] as $manual) {
                self::assertSame($manual, Visual::statisticAppearance(['headwear' => $manual], $date)['headwear']);
            }
        }
    }
}
