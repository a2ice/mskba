<?php

namespace Tests\Unit\VenueIntegration;

use App\Modules\VenueIntegration\Application\Services\FindSportGrid;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class FindSportGridTest extends TestCase
{
    private function cell(CarbonImmutable $start, int $minutes, string $status, ?int $price, bool $complete = true): object
    {
        return (object) [
            'starts_at' => $start,
            'ends_at' => $start->addMinutes($minutes),
            'status' => $status,
            'price_minor' => $price,
            'day_complete' => $complete,
        ];
    }

    public function test_overlap_preserves_kopecks_when_splitting_a_coarser_source_cell(): void
    {
        $start = CarbonImmutable::parse('2026-12-05 06:00', 'Europe/Moscow');
        $slots = collect([$this->cell($start, 30, 'available', 162501)]);
        $first = FindSportGrid::project($slots, $start, $start->addMinutes(15));
        $second = FindSportGrid::project($slots, $start->addMinutes(15), $start->addMinutes(30));

        $this->assertSame('available', $first['status']);
        $this->assertSame('available', $second['status']);
        $this->assertSame(162501, $first['price_minor'] + $second['price_minor']);
    }

    public function test_gaps_and_incomplete_source_data_never_become_free(): void
    {
        $start = CarbonImmutable::parse('2026-12-05 06:00', 'Europe/Moscow');
        $first = $this->cell($start, 5, 'available', 29167);
        $third = $this->cell($start->addMinutes(10), 5, 'available', 29167);
        $incomplete = $this->cell($start->addMinutes(5), 5, 'available', 29166, false);

        foreach ([collect([$first, $third]), collect([$first, $incomplete, $third])] as $slots) {
            $this->assertSame(['status' => 'unknown', 'price_minor' => null],
                FindSportGrid::project($slots, $start, $start->addMinutes(15)));
        }
        $booked = $this->cell($start->addMinutes(5), 5, 'booked', 29166);
        $this->assertSame(['status' => 'booked', 'price_minor' => 87500],
            FindSportGrid::project(collect([$first, $booked, $third]), $start, $start->addMinutes(15)));
    }
}
