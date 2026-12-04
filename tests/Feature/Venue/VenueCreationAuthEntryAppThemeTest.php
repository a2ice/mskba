<?php

namespace Tests\Feature\Venue;

use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

final class VenueCreationAuthEntryAppThemeTest extends TestCase
{
    use RefreshDatabase;

    private string $previousTheme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousTheme = (string) config('themes.active');
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        View::getFinder()->flush();
    }

    protected function tearDown(): void
    {
        config()->set('themes.active', $this->previousTheme);
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/'.$this->previousTheme.'/views'));
        View::getFinder()->flush();
        parent::tearDown();
    }

    public function test_guest_can_fill_wizard_and_authenticates_only_at_final_confirmation(): void
    {
        $response = $this->get('/venues/create?from=catalog&sort=new');
        $response->assertOk()
            ->assertSee('data-venue-wizard', false)
            ->assertSee('data-wizard-step="3"', false)
            ->assertSee('data-venue-auth-trigger', false)
            ->assertSee('data-auth-mode="login"', false)
            ->assertSee('data-auth-redirect="/venues/create?from=catalog&amp;sort=new"', false)
            ->assertSee('id="mskba-auth-dialog-root"', false)
            ->assertDontSee('Для продолжения войдите или зарегистрируйтесь')
            ->assertDontSee('data-dock-summary', false)
            ->assertDontSee('data-scene-summary', false);

        $this->postJson(route('venues.store'), [])->assertUnauthorized();
        $this->assertDatabaseCount('venues', 0);
    }

    public function test_existing_login_returns_guest_to_exact_venue_creator_url(): void
    {
        $target = '/venues/create?from=catalog&sort=new';
        $user = User::factory()->create([
            'username' => 'venue_creator_return',
            'password' => 'password',
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $this->get($target)->assertOk()->assertSee('data-venue-auth-trigger', false);
        $this->postJson(route('auth.login'), [
            'login' => $user->username,
            'password' => 'password',
            'redirect_to' => $target,
        ])->assertOk()->assertJsonPath('redirect_url', url($target));
        $this->assertAuthenticatedAs($user);
        $this->get($target)->assertOk()
            ->assertSee('data-venue-wizard', false)
            ->assertDontSee('data-venue-auth-trigger', false);
        $this->assertDatabaseCount('venues', 0);
    }

    public function test_creator_defaults_to_indoor_parquet_but_preserves_old_values(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->actingAs($user)->get(route('venues.create'))
            ->assertOk()
            ->assertSee('id="venue-create-heading">Регистрация <span>площадки</span>', false)
            ->assertSee('name="initial_courts[0][environment]" value="indoor" required data-court-environment checked', false)
            ->assertSee('value="parquet" selected', false)
            ->assertSee('name="initial_courts[__IDX__][environment]" value="indoor" required data-court-environment checked', false);

        $this->withSession(['_old_input' => ['initial_courts' => [
            ['name' => 'Корт', 'environment' => 'outdoor', 'surface_type' => 'asphalt', 'hoops_count' => 1],
        ]]])->get(route('venues.create'))
            ->assertOk()
            ->assertSee('name="initial_courts[0][environment]" value="outdoor" required data-court-environment checked', false)
            ->assertSee('value="asphalt" selected', false);
    }

    public function test_unconfirmed_user_gets_creation_form_instead_of_auth_gate(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->actingAs($user)->get(route('venues.create'))
            ->assertOk()
            ->assertSee('data-mskba-venue-create', false)
            ->assertDontSee('Для продолжения войдите или зарегистрируйтесь');
    }
}
