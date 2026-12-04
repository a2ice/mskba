<?php

namespace Tests\Feature;

use Tests\TestCase;

final class UiStudioAccessTest extends TestCase
{
    public function test_studio_routes_are_absent_in_normal_environment(): void
    {
        $this->assertFalse(app('router')->has('ui-studio.show'));
        $this->assertFalse(app('router')->has('ui-studio.asset'));
    }

    public function test_studio_requires_separate_credentials_and_exact_host(): void
    {
        $this->enableStudio();

        $this->get('http://other.example/uikit')->assertNotFound();
        $this->get('http://ui.mskba.test/uikit')->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Basic realm="MSKBA UI Studio"');
        $this->withBasicAuth('reviewer', 'wrong')->get('http://ui.mskba.test/uikit')->assertUnauthorized();
        $this->withBasicAuth('reviewer', 'fixture-secret')->get('http://ui.mskba.test/uikit')
            ->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('MSKBA UI Studio')->assertSee('unified-chat');
    }

    public function test_studio_prefers_light_theme_when_no_theme_is_requested(): void
    {
        $this->enableStudio();

        $this->withBasicAuth('reviewer', 'fixture-secret')
            ->get('http://ui.mskba.test/uikit/unified-chat')
            ->assertOk()->assertViewHas('theme', 'court_day');

        $this->get('http://ui.mskba.test/uikit/unified-chat?theme=arena_night')
            ->assertOk()->assertViewHas('theme', 'arena_night');
    }

    public function test_compare_uses_identical_fixture_width_and_explicit_theme_identity(): void
    {
        $this->enableStudio();

        $this->withBasicAuth('reviewer', 'fixture-secret')
            ->get('http://ui.mskba.test/uikit/unified-chat?theme=arena_night&compare=court_day&width=390&state=empty')
            ->assertOk()->assertSee('arena_night')->assertSee('court_day')
            ->assertSee('width="390"', false)->assertSee('theme_hash=');
    }

    public function test_stale_theme_asset_revision_is_rejected(): void
    {
        $this->enableStudio();

        $this->withBasicAuth('reviewer', 'fixture-secret')
            ->get('http://ui.mskba.test/uikit/theme-assets/arena_night/'.str_repeat('0', 64).'/css')
            ->assertStatus(409);
    }

    public function test_venue_creator_fixture_renders_without_product_database(): void
    {
        $this->enableStudio();
        $this->withoutVite();

        $this->withBasicAuth('reviewer', 'fixture-secret')
            ->get('http://ui.mskba.test/uikit/venue-creator?embed=1&theme=court_day&width=390&state=half')
            ->assertOk()
            ->assertSee('data-venue-wizard', false)
            ->assertSee('data-venue-studio', false)
            ->assertSee('data-court-dimensions', false)
            ->assertSee('data-wizard-review', false)
            ->assertSee('data-stage', false);
    }

    public function test_unified_header_fixture_keeps_help_when_no_other_actions_exist(): void
    {
        $this->enableStudio();
        $this->withoutVite();

        $this->withBasicAuth('reviewer', 'fixture-secret')
            ->get('http://ui.mskba.test/uikit/unified-header?embed=1&theme=court_day&width=390&state=help-only')
            ->assertOk()
            ->assertSee('app-unified-menu__navigation mskba-scroll', false)
            ->assertSee('app-unified-menu__actions mskba-scroll', false)
            ->assertSee('data-context-help ', false)
            ->assertDontSee('data-app-context-share', false)
            ->assertDontSee('data-context-placeholder=', false);
    }

    private function enableStudio(): void
    {
        $this->app->instance('env', 'ui-studio');
        config()->set([
            'ui-studio.enabled' => true,
            'ui-studio.host' => 'ui.mskba.test',
            'ui-studio.user' => 'reviewer',
            'ui-studio.password_hash' => password_hash('fixture-secret', PASSWORD_BCRYPT),
        ]);
        require base_path('routes/ui-studio.php');
        app('router')->getRoutes()->refreshNameLookups();
    }
}
