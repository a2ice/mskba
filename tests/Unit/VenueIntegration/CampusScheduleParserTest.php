<?php

namespace Tests\Unit\VenueIntegration;

use App\Modules\VenueIntegration\Infrastructure\Adapters\CampusScheduleParser;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CampusScheduleParserTest extends TestCase
{
    private function start(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-10', 'Europe/Moscow');
    }

    private function week(): array
    {
        $rows = [];
        for ($i = 0; $i < 672; $i++) {
            $rows[] = [
                'dt' => $this->start()->addMinutes(15 * $i)->toIso8601String(),
                'is_available' => $i !== 38,
                'amount' => $i < 48 ? 625.0 : 1000.0,
            ];
        }

        return $rows;
    }

    private function page(): string
    {
        return <<<'HTML'
<script src="https://cdn.jsdelivr.net/gh/iwnow/builds/booking-calendar/bit-booking-calendar-0.6.1.umd.js"></script>
<script>
var calendar = new BookingCalendar.createCalendar(root, {
    sections: [
        // { id: 1, name: 'Whole court' }
    ],
    getSlotsUrl: 'https://campus-crm.beinteam.ru/api/places/69/booking-slots',
    deltaHour: 0.5,
    objectId: 43,
    placeId: 69,
    postBookingUrl: 'https://campus-crm.beinteam.ru/api/public/orders'
});
</script>
HTML;
    }

    public function test_identifies_actual_calendar_not_a_booking_endpoint(): void
    {
        $this->assertSame(
            ['place_id' => 69, 'minimum_minutes' => 60],
            (new CampusScheduleParser)->identify($this->page()),
        );
    }

    public function test_rejects_mismatched_place_or_untrusted_host(): void
    {
        $this->expectException(RuntimeException::class);
        (new CampusScheduleParser)->identify(str_replace('placeId: 69', 'placeId: 70', $this->page()));
    }

    public function test_rejects_untrusted_slot_url(): void
    {
        $this->expectException(RuntimeException::class);
        (new CampusScheduleParser)->identify(str_replace('campus-crm.beinteam.ru/api/places', 'other.example/api/places', $this->page()));
    }

    public function test_preserves_raw_prices_availability_and_midnight_boundary(): void
    {
        $result = (new CampusScheduleParser)->parse(json_encode($this->week(), JSON_THROW_ON_ERROR), 69, $this->start(), 60);
        $this->assertSame('Campus', $result['provider']);
        $this->assertSame(15, $result['step_minutes']);
        $this->assertSame(60, $result['minimum_minutes']);
        $this->assertCount(7, $result['days']);
        $day = $result['days'][0];
        $this->assertTrue($day['complete']);
        $this->assertSame(96, $day['slot_count']);
        $this->assertSame(250000, array_sum(array_column(array_slice($day['slots'], 0, 4), 'price_minor')));
        $this->assertSame(200000, array_sum(array_column(array_slice($day['slots'], 48, 2), 'price_minor')));
        $this->assertSame('unavailable', $day['slots'][38]['status']);
        $this->assertSame('00:00', $day['slots'][95]['ends_at']);
        $this->assertSame('2026-12-16', $result['days'][6]['date']);
    }

    public function test_unavailable_null_amount_is_known_unavailability_not_free_price(): void
    {
        $rows = $this->week();
        $rows[38]['amount'] = null;
        $result = (new CampusScheduleParser)->parse(json_encode($rows, JSON_THROW_ON_ERROR), 69, $this->start(), 60);
        $day = $result['days'][0];
        $this->assertTrue($day['complete']);
        $this->assertSame('unavailable', $day['slots'][38]['status']);
        $this->assertNull($day['slots'][38]['price_minor']);
        $this->assertSame(1, $day['counts']['unavailable']);
        $this->assertSame(0, $day['counts']['unknown']);

        $rows[38]['is_available'] = true;
        $this->expectException(RuntimeException::class);
        (new CampusScheduleParser)->parse(json_encode($rows, JSON_THROW_ON_ERROR), 69, $this->start(), 60);
    }

    public function test_incomplete_days_do_not_confirm_availability(): void
    {
        $rows = $this->week();
        array_splice($rows, 10, 1);
        $result = (new CampusScheduleParser)->parse(json_encode($rows, JSON_THROW_ON_ERROR), 69, $this->start(), 60);
        $this->assertFalse($result['days'][0]['complete']);
        $this->assertSame(0, $result['days'][0]['counts']['available']);
        $this->assertSame('unknown', $result['days'][0]['slots'][10]['status']);
        $this->assertTrue($result['days'][1]['complete']);
    }

    public function test_duplicate_interval_is_rejected(): void
    {
        $rows = $this->week();
        $rows[1] = $rows[0];
        $this->expectException(RuntimeException::class);
        (new CampusScheduleParser)->parse(json_encode($rows, JSON_THROW_ON_ERROR), 69, $this->start(), 60);
    }

    public function test_missing_availability_is_not_free(): void
    {
        $rows = $this->week();
        unset($rows[0]['is_available']);
        $this->expectException(RuntimeException::class);
        (new CampusScheduleParser)->parse(json_encode($rows, JSON_THROW_ON_ERROR), 69, $this->start(), 60);
    }
}
