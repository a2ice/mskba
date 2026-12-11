<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class VenuesMapZoomChevronTest extends TestCase
{
    use RefreshDatabase;

    public function test_publisher_refuses_non_staging_environment(): void
    {
        $this->artisan('mskba:venues-map:zoom-chevrons', ['--apply' => true])
            ->assertExitCode(1);
    }
}
