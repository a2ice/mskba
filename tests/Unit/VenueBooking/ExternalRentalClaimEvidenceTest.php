<?php

namespace Tests\Unit\VenueBooking;

use App\Modules\VenueBooking\Application\Services\ExternalRentalClaimEvidence as Evidence;
use PHPUnit\Framework\TestCase;

final class ExternalRentalClaimEvidenceTest extends TestCase
{
    private function fact(int $start, int $end, string $status = 'booked', bool $fresh = true): array
    {
        return compact('start', 'end', 'status', 'fresh');
    }

    public function test_full_union_of_fresh_booked_facts_only(): void
    {
        $this->assertTrue(Evidence::covers([$this->fact(810, 840), $this->fact(780, 820)], 780, 840));
        $this->assertTrue(Evidence::covers([$this->fact(750, 900)], 780, 840));
        $this->assertFalse(Evidence::covers([$this->fact(780, 810)], 780, 840));
        $this->assertFalse(Evidence::covers([$this->fact(780, 800), $this->fact(810, 840)], 780, 840));
        $this->assertFalse(Evidence::covers([$this->fact(780, 840), $this->fact(800, 810, 'available')], 780, 840));
        $this->assertFalse(Evidence::covers([$this->fact(780, 840, 'booked', false)], 780, 840));
        $this->assertFalse(Evidence::covers([], 780, 840));
        $this->assertFalse(Evidence::covers([$this->fact(780, 840)], 840, 840));
    }

    public function test_authoritative_day_requires_each_exact_eligible_cell(): void
    {
        $day = ['step_minutes' => 30, 'booking_enabled' => true, 'stale' => false, 'refresh_state' => 'fresh',
            'slots' => [
                ['starts_at' => '13:00', 'ends_at' => '13:30', 'status' => 'booked', 'stale' => false, 'external_claim_allowed' => true],
                ['starts_at' => '13:30', 'ends_at' => '14:00', 'status' => 'booked', 'stale' => false, 'external_claim_allowed' => true],
            ]];
        $this->assertTrue(Evidence::accepts($day, 780, 840));
        $this->assertFalse(Evidence::accepts($day, 781, 840));
        $this->assertFalse(Evidence::accepts($day, 780, 870));
        $this->assertFalse(Evidence::accepts([...$day, 'stale' => true], 780, 840));
        $this->assertFalse(Evidence::accepts([...$day, 'refresh_state' => 'failed'], 780, 840));
        $this->assertFalse(Evidence::accepts([...$day, 'booking_enabled' => false], 780, 840));
        $day['slots'][1]['external_claim_allowed'] = false;
        $this->assertFalse(Evidence::accepts($day, 780, 840));
    }
}
