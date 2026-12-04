<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Domain\Models\User;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

final class AccountInterfaceSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $this->withoutVite();
    }

    public function test_visibility_defaults_to_true_and_is_private_and_reversible(): void
    {
        $one = User::factory()->create();
        $two = User::factory()->create();
        $this->assertTrue($one->fresh()->show_help_launcher);
        $this->actingAs($one)->patchJson(route('account.settings.interface.update'), [
            'show_help_launcher' => false,
        ])->assertOk()->assertJsonPath('show_help_launcher', false);
        $this->assertFalse($one->fresh()->show_help_launcher);
        $this->assertTrue($two->fresh()->show_help_launcher);
        $this->get(route('account.settings.interface'))->assertOk()
            ->assertSee('Показывать кнопку помощи')
            ->assertSee('Сбросить положение кнопки помощи');
        $this->getJson(route('faq.help-content'))->assertOk()
            ->assertJsonPath('show_help_launcher', false);
        $this->patch(route('account.settings.interface.update'), [
            'show_help_launcher' => '1',
        ])->assertRedirect(route('account.settings.interface'));
        $this->assertTrue($one->fresh()->show_help_launcher);
    }

    public function test_guest_and_invalid_updates_cannot_change_account_preference(): void
    {
        $user = User::factory()->create();
        $this->patchJson(route('account.settings.interface.update'), [
            'show_help_launcher' => false,
        ])->assertUnauthorized();
        $this->actingAs($user)->patchJson(route('account.settings.interface.update'), [
            'show_help_launcher' => 'invalid',
        ])->assertUnprocessable()->assertJsonValidationErrors('show_help_launcher');
        $this->assertTrue($user->fresh()->show_help_launcher);
    }
}
