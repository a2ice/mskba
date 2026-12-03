<?php

namespace Tests\Feature\Venue;

use App\Modules\Location\Domain\Models\Address;
use App\Modules\Location\Domain\Models\City;
use App\Modules\Location\Domain\Models\Location;
use App\Modules\Location\Domain\Models\MetroStation;
use App\Modules\Venue\Application\UseCases\ListVenuesHandler;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

final class VenueCatalogMetroFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_metro_union_and_nearby_priority_use_same_access_aware_catalogue(): void
    {
        config(['themes.active' => 'mskba_app']);
        $this->app->forgetInstance(ThemeResolver::class);
        View::getFinder()->replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        $first = MetroStation::factory()->create(['name' => 'MetroTestAlpha']);
        $second = MetroStation::factory()->create(['name' => 'MetroTestBeta']);
        $city = City::factory()->create();
        $otherCity = City::factory()->create();
        $make = function (string $name, City $city, array $stations, bool $published = true, float $lat = 55.75): Venue {
            $address = Address::factory()->create(['city_id' => $city->id, 'latitude' => $lat, 'longitude' => 37.62]);
            $location = Location::factory()->create(['address_id' => $address->id]);
            $location->metroStations()->attach($stations);

            return Venue::factory()->create([
                'name' => $name, 'location_id' => $location->id,
                'status' => VenueStatusEnum::CONFIRMED, 'is_published' => $published,
            ]);
        };

        $a = $make('MetroVenueA', $city, [$first->id]);
        $b = $make('MetroVenueB', $otherCity, [$second->id], true, 55.90);
        $both = $make('MetroVenueBoth', $city, [$first->id, $second->id], true, 55.90);
        $near = $make('MetroVenueNear', $city, []);
        $make('MetroVenueHidden', $city, [$first->id], false);
        $metro = ['metro_station_ids' => [$second->id, $first->id]];
        $radius = ['latitude' => 55.75, 'longitude' => 37.62, 'radius_km' => 1];

        $handler = app(ListVenuesHandler::class);
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $both->id], collect($handler->handle(null, filters: $metro))->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$a->id, $both->id], collect($handler->handle(null, filters: $metro + ['city_id' => $city->id]))->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$a->id, $near->id], collect($handler->handle(null, filters: $radius + $metro + ['city_id' => $otherCity->id]))->pluck('id')->all());

        $this->getJson(route('venues', $metro + ['fragment' => 'count']))->assertOk()->assertJsonPath('total', 3);
        $this->getJson(route('venues', $radius + $metro + ['city_id' => $otherCity->id, 'fragment' => 'count']))->assertOk()->assertJsonPath('total', 2);
        $items = $this->getJson(route('venues', $metro + ['fragment' => 'items']))->assertOk()->assertJsonPath('total', 3);
        $this->assertStringContainsString('MetroVenueBoth', $items->json('html'));
        $this->assertStringNotContainsString('MetroVenueHidden', $items->json('html'));
        $this->get(route('venues', $metro + ['view' => 'map']))->assertOk()
            ->assertSee('MetroVenueA')->assertSee('MetroVenueB')->assertDontSee('MetroVenueNear')
            ->assertSee('name="metro_station_ids[]"', false)
            ->assertSee('data-active-filter-key="metro_station_ids:'.$first->id.'"', false)
            ->assertSee('data-active-filter-key="metro_station_ids:'.$second->id.'"', false)
            ->assertSee('data-active-filter-source-url', false)
            ->assertSee('data-catalog-result-region', false);
        $this->get(route('venues', ['metro_station_ids' => [$second->id], 'view' => 'map']))
            ->assertOk()
            ->assertDontSee('data-active-filter-key="metro_station_ids:'.$first->id.'"', false)
            ->assertSee('data-active-filter-key="metro_station_ids:'.$second->id.'"', false)
            ->assertSee('MetroVenueB')
            ->assertSee('MetroVenueBoth')
            ->assertDontSee('MetroVenueNear');
        $this->getJson(route('venues', ['metro_station_ids' => [-1]]))->assertUnprocessable()
            ->assertJsonValidationErrors('metro_station_ids.0');
        $this->getJson(route('venues', ['metro_station_ids' => 'invalid']))->assertUnprocessable()
            ->assertJsonValidationErrors('metro_station_ids');
    }
}
