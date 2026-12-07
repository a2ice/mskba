<?php

namespace Tests\Unit\Venue;

use App\Modules\Venue\Application\Services\RentalOccupancyEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RentalOccupancyEvidenceTest extends TestCase
{
    private function facts(array $ranges): Collection
    {
        return new Collection(array_map(fn ($range) => (object) [
            'start_minute' => $range[0],
            'end_minute' => $range[1],
            'status' => $range[2] ?? 'available',
        ], $ranges));
    }

    public function test_gaps_are_complement_of_union_not_sum_of_overlaps(): void
    {
        $service = new RentalOccupancyEvidence;
        $this->assertSame([['start' => 600, 'end' => 660]], $service->gaps($this->facts([]), 600, 660));
        $this->assertSame([['start' => 640, 'end' => 660]], $service->gaps($this->facts([[600, 640], [620, 640]]), 600, 660));
        $this->assertSame([], $service->gaps($this->facts([[630, 660], [600, 630]]), 600, 660));
        $this->assertSame([['start' => 610, 'end' => 650]], $service->gaps($this->facts([[590, 610], [650, 700]]), 600, 660));
    }

    public function test_confirmed_free_requires_complete_and_noncontradictory_coverage(): void
    {
        $service = new RentalOccupancyEvidence;
        $start = CarbonImmutable::parse('2026-12-14 10:00', 'Europe/Moscow');
        $end = $start->addHour();
        $service->assertConfirmedFree($this->facts([[600, 630], [630, 660]]), $start, $end);
        $service->assertConfirmedFree($this->facts([[590, 670]]), $start, $end);
        $this->addToAssertionCount(2);
        foreach ([
            [],
            [[600, 630]],
            [[600, 640], [620, 640]],
            [[600, 660], [630, 640, 'booked']],
            [[600, 660], [630, 640, 'unknown']],
        ] as $ranges) {
            try {
                $service->assertConfirmedFree($this->facts($ranges), $start, $end);
                $this->fail('Incomplete or conflicting facts cannot prove free inventory.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('уточнения', $exception->getMessage());
            }
        }
    }

    public function test_dst_fold_and_outward_rounded_end_fail_closed(): void
    {
        $service = new RentalOccupancyEvidence;
        $start = CarbonImmutable::parse('2026-12-14 10:00', 'Europe/Moscow');
        try {
            $service->assertConfirmedFree($this->facts([[600, 660]]), $start, $start->addHour()->addSecond());
            $this->fail('Partial minute beyond evidence must not be accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('уточнения', $exception->getMessage());
        }

        $fold = CarbonImmutable::parse('2026-10-25 01:00', 'Europe/Stockholm');
        $this->expectException(InvalidArgumentException::class);
        $service->assertConfirmedFree($this->facts([[0, 1440]]), $fold, $fold->addMinutes(30));
    }
}
