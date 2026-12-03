<?php

namespace Tests\Unit;

use App\Presentation\Http\CatalogFilterChips;
use PHPUnit\Framework\TestCase;

final class CatalogFilterChipsTest extends TestCase
{
    public function test_removal_links_preserve_unrelated_criteria_and_remove_dependencies(): void
    {
        $chips = new CatalogFilterChips('https://mskba.ru/venues', [
            'metro_station_ids' => [12, 34],
            'city_id' => 7, 'district_id' => 2,
            'view' => 'map', 'sort' => 'rating_desc', 'page' => 3,
        ]);
        $chips->each('metro_station_ids', [12, 34], [12, 34], fn ($id) => $id, fn ($id) => 'Metro '.$id)
            ->one('city_id', 7, 'Москва', ['district_id']);
        $this->assertCount(3, $chips->all());
        parse_str(parse_url($chips->all()[0]['removeUrl'], PHP_URL_QUERY), $single);
        $this->assertSame(['34'], $single['metro_station_ids']);
        $this->assertSame('map', $single['view']);
        $this->assertSame('rating_desc', $single['sort']);
        $this->assertArrayNotHasKey('page', $single);
        parse_str(parse_url($chips->all()[2]['removeUrl'], PHP_URL_QUERY), $city);
        $this->assertArrayNotHasKey('city_id', $city);
        $this->assertArrayNotHasKey('district_id', $city);
        $this->assertSame(['12', '34'], $city['metro_station_ids']);
    }
}
