<?php

namespace Tests\Feature;

use App\Modules\Content\Application\Services\PageBuilderMarkup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class VenuesMapContainerPlateTest extends TestCase
{
    use RefreshDatabase;

    public function test_rollback_baselines_are_preserved(): void
    {
        foreach (['html', 'css'] as $extension) {
            $previous = resource_path(
                'page-builder/versions/venues-map-live-v4-20261022.'.$extension,
            );
            $current = resource_path('page-builder/venues-map.'.$extension);
            $this->assertFileExists($previous);
            $this->assertNotSame(file_get_contents($previous), file_get_contents($current));
        }
    }

    public function test_command_refuses_to_publish_to_non_staging_environment(): void
    {
        $this->artisan('mskba:venues-map:container-plate', ['--apply' => true])
            ->assertExitCode(1);
    }
}
