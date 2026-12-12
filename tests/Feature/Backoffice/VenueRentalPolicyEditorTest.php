<?php

namespace Tests\Feature\Backoffice;

use App\Filament\Backoffice\Resources\Venues\Pages\EditVenue;
use App\Filament\Backoffice\Resources\Venues\Support\VenueRentalPolicyEditor;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\EffectiveCourtPolicy;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class VenueRentalPolicyEditorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.venue_rental.rental_flow', true);
    }

    private function superadmin(): User
    {
        $user = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $user->createProfile([]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('backoffice'));

        return $user;
    }

    public function test_filament_venue_editor_creates_and_versions_rental_policy_used_by_inheriting_courts(): void
    {
        $user = $this->superadmin();
        $venue = Venue::factory()->create(['requires_payment' => true]);
        $court = $venue->primaryCourt()->firstOrFail();
        $editor = app(VenueRentalPolicyEditor::class);

        $this->assertTrue($editor->canManage($venue));
        $fields = $editor->fields($venue);
        $this->assertFalse($fields['rental_policy_enabled']);
        $this->assertTrue($fields['rental_policy_requires_payment']);

        // A regular venue save with disabled/unpublished rental must not
        // create an unusable policy with default prices.
        $editor->save($venue, $user, $fields);
        $this->assertSame(0, VenueBookingPolicy::query()->where('venue_id', $venue->id)->count());

        $fields['rental_policy_enabled'] = true;
        $fields['rental_policy_requires_payment'] = true;
        $fields['rental_policy_whole_price_rub'] = '1500.50';
        $fields['rental_policy_minimum_lead_time_minutes'] = 0;
        $editor->save($venue, $user, $fields);

        $policy = VenueBookingPolicy::query()
            ->where('venue_id', $venue->id)->where('active_marker', true)->firstOrFail();
        $this->assertSame(1, $policy->version);
        $this->assertTrue($policy->is_enabled);
        $this->assertTrue($policy->requires_payment);
        $this->assertSame(150050, $policy->whole_price_per_step_minor);

        $effective = app(EffectiveCourtPolicy::class)->resolve($venue->refresh(), $court->refresh(), $policy);
        $this->assertTrue($effective['rental_enabled']);
        $this->assertTrue($effective['requires_payment']);
        $this->assertSame(150050, $effective['whole_price_per_step_minor']);

        // Saving an unchanged venue does not create unnecessary versions.
        $editor->save($venue, $user, $editor->fields($venue));
        $this->assertSame(1, VenueBookingPolicy::query()->where('venue_id', $venue->id)->count());

        $disabled = $editor->fields($venue);
        $disabled['rental_policy_enabled'] = false;
        $editor->save($venue, $user, $disabled);
        $this->assertSame(2, VenueBookingPolicy::query()->where('venue_id', $venue->id)->count());
        $disabledPolicy = VenueBookingPolicy::query()
            ->where('venue_id', $venue->id)->where('active_marker', true)->firstOrFail();
        $this->assertFalse($disabledPolicy->is_enabled);
        $this->assertFalse(app(EffectiveCourtPolicy::class)
            ->resolve($venue->refresh(), $court->refresh(), $disabledPolicy)['rental_enabled']);

        $enabled = $editor->fields($venue);
        $enabled['rental_policy_enabled'] = true;
        $editor->save($venue, $user, $enabled);
        $this->assertSame(3, VenueBookingPolicy::query()->where('venue_id', $venue->id)->count());
        $this->assertTrue(VenueBookingPolicy::query()
            ->where('venue_id', $venue->id)->where('active_marker', true)->firstOrFail()->is_enabled);
    }

    public function test_rental_section_saves_only_its_fields_and_rejects_stale_version(): void
    {
        $user = $this->superadmin();
        $venue = Venue::factory()->create(['requires_payment' => false, 'occupancy_requires_confirmation' => false]);
        $editor = app(VenueRentalPolicyEditor::class);
        $initial = $editor->fields($venue);
        $initial['rental_policy_enabled'] = true;
        $editor->save($venue, $user, $initial);
        $state = $editor->sectionState($venue);

        $draft = array_replace($state['fields'], [
            'name' => 'Unsaved name',
            'rental_policy_maximum_duration_minutes' => 240,
            'rental_policy_hold_duration_minutes' => 75,
            'occupancy_requires_confirmation' => true,
        ]);
        $saved = $editor->saveSection($venue, $user, 'limits', $draft, $state['version'], false);
        $this->assertSame(2, $saved['version']);
        $this->assertSame(240, $saved['fields']['rental_policy_maximum_duration_minutes']);
        $this->assertSame(30, $saved['fields']['rental_policy_hold_duration_minutes']);
        $this->assertFalse($saved['fields']['occupancy_requires_confirmation']);
        $this->assertSame($venue->name, $venue->fresh()->name);

        $same = $editor->saveSection($venue, $user, 'limits', $draft, $saved['version'], false);
        $this->assertSame($saved['version'], $same['version']);

        try {
            $editor->saveSection($venue, $user, 'hold', $draft, $state['version'], false);
            $this->fail('A stale editor must not overwrite the current rental policy.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.rental_policy_enabled', $exception->errors());
        }
        $this->assertSame(30, $editor->sectionState($venue)['fields']['rental_policy_hold_duration_minutes']);
    }

    public function test_invalid_rental_section_does_not_save_occupancy_or_publish_policy(): void
    {
        $user = $this->superadmin();
        $venue = Venue::factory()->create(['requires_payment' => false, 'occupancy_requires_confirmation' => false]);
        $editor = app(VenueRentalPolicyEditor::class);
        $initial = $editor->fields($venue);
        $initial['rental_policy_enabled'] = true;
        $editor->save($venue, $user, $initial);
        $state = $editor->sectionState($venue);

        try {
            $editor->saveSection($venue, $user, 'access', [
                'rental_policy_requires_payment' => true,
                'occupancy_requires_confirmation' => true,
                'rental_policy_whole_price_rub' => '1500', // unsaved prices section
            ], $state['version'], false);
            $this->fail('A paid policy requires an already saved or jointly submitted valid price.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.rental_policy_enabled', $exception->errors());
        }
        $this->assertFalse($venue->fresh()->occupancy_requires_confirmation);
        $this->assertSame($state['version'], $editor->sectionState($venue)['version']);
    }

    public function test_livewire_rental_section_does_not_save_other_drafts(): void
    {
        $user = $this->superadmin();
        $venue = Venue::factory()->create(['requires_payment' => false]);
        $editor = app(VenueRentalPolicyEditor::class);
        $fields = $editor->fields($venue);
        $fields['rental_policy_enabled'] = true;
        $editor->save($venue, $user, $fields);

        Livewire::test(EditVenue::class, ['record' => $venue->getRouteKey()])
            ->fillForm([
                'name' => 'Несохранённое название',
                'rental_policy_maximum_duration_minutes' => 240,
                'rental_policy_hold_duration_minutes' => 75,
            ])
            ->call('saveRentalSection', 'limits')
            ->assertHasNoFormErrors()
            ->assertSet('data.name', 'Несохранённое название')
            ->assertSet('data.rental_policy_hold_duration_minutes', 75)
            ->call('saveRentalSection', 'hold')
            ->assertHasNoFormErrors();

        $state = $editor->sectionState($venue->fresh());
        $this->assertSame(3, $state['version']);
        $this->assertSame(240, $state['fields']['rental_policy_maximum_duration_minutes']);
        $this->assertSame(75, $state['fields']['rental_policy_hold_duration_minutes']);
        $this->assertSame($venue->name, $venue->fresh()->name);
    }

    public function test_court_application_preserves_inheritance_and_rejects_changed_preview(): void
    {
        $user = $this->superadmin();
        $venue = Venue::factory()->create(['requires_payment' => true]);
        $inherited = $venue->primaryCourt()->firstOrFail();
        $inherited->update(['requires_payment' => null, 'whole_price_per_step_minor' => null, 'minimum_duration_minutes' => null]);
        $override = $venue->courts()->create([
            'name' => 'Индивидуальный', 'alias' => 'individual', 'environment' => $inherited->environment->value,
            'time_step_minutes' => 60, 'minimum_duration_minutes' => 60,
            'whole_price_per_step_minor' => 0, 'requires_payment' => false,
        ]);
        $editor = app(VenueRentalPolicyEditor::class);
        $fields = $editor->fields($venue);
        $fields['rental_policy_enabled'] = true;
        $fields['rental_policy_whole_price_rub'] = '1000';
        $editor->save($venue, $user, $fields);
        $state = $editor->sectionState($venue);
        $unchanged = $editor->previewCourts($venue, 'prices', ['rental_policy_whole_price_rub' => '1000.00'],
            $state['version'], $state['fields']['occupancy_requires_confirmation']);
        $this->assertSame([], $unchanged['courts']);

        $draft = ['rental_policy_whole_price_rub' => '1500'];
        $preview = $editor->previewCourts($venue, 'prices', $draft, $state['version'], $state['fields']['occupancy_requires_confirmation']);
        $this->assertSame([$override->id], array_column($preview['courts'], 'id'));
        $this->assertSame(300000, $preview['courts'][0]['changes'][0]['after']);

        $override->update(['whole_price_per_step_minor' => 100]);
        try {
            $editor->saveSection($venue, $user, 'prices', $draft, $state['version'], $state['fields']['occupancy_requires_confirmation'], [
                'token' => $preview['token'], 'court_ids' => [$override->id],
            ]);
            $this->fail('A changed court must invalidate the preview.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.rental_policy_enabled', $exception->errors());
        }
        $this->assertSame($state['version'], $editor->sectionState($venue)['version']);
        $preview = $editor->previewCourts($venue, 'prices', $draft, $state['version'], $state['fields']['occupancy_requires_confirmation']);
        $editor->saveSection($venue, $user, 'prices', $draft, $state['version'], $state['fields']['occupancy_requires_confirmation'], [
            'token' => $preview['token'], 'court_ids' => [$override->id],
        ]);
        $this->assertNull($inherited->fresh()->whole_price_per_step_minor);
        $this->assertSame(300000, $override->fresh()->whole_price_per_step_minor);
        $this->assertFalse($override->fresh()->requires_payment);
    }

    public function test_rental_step_change_does_not_reinterpret_existing_court_base_price(): void
    {
        $user = $this->superadmin();
        $venue = Venue::factory()->create(['requires_payment' => true]);
        $court = $venue->primaryCourt()->firstOrFail();
        $court->update(['whole_price_per_step_minor' => 100000]);
        $editor = app(VenueRentalPolicyEditor::class);
        $fields = $editor->fields($venue);
        $fields['rental_policy_enabled'] = true;
        $fields['rental_policy_whole_price_rub'] = '1000';
        $editor->save($venue, $user, $fields);
        $state = $editor->sectionState($venue);

        try {
            $editor->saveSection($venue, $user, 'limits', ['rental_policy_time_step_minutes' => 60],
                $state['version'], $state['fields']['occupancy_requires_confirmation']);
            $this->fail('A price per step cannot be silently reinterpreted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.rental_policy_time_step_minutes', $exception->errors());
        }
        $this->assertSame(30, $editor->sectionState($venue)['fields']['rental_policy_time_step_minutes']);
        $this->assertSame(100000, $court->fresh()->whole_price_per_step_minor);
    }

    public function test_inline_rental_rejects_paid_zero_price_without_creating_policy(): void
    {
        $user = $this->superadmin();
        $venue = Venue::factory()->create();
        $editor = app(VenueRentalPolicyEditor::class);
        $data = $editor->fields($venue);
        $data['rental_policy_enabled'] = true;
        $data['rental_policy_requires_payment'] = true;
        $data['rental_policy_whole_price_rub'] = '0';

        try {
            $editor->save($venue, $user, $data);
            $this->fail('Paid rental cannot be enabled with a zero base price.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.rental_policy_enabled', $exception->errors());
        }

        $this->assertSame(0, VenueBookingPolicy::query()->where('venue_id', $venue->id)->count());
    }

    public function test_fillet_rental_toggle_is_not_exposed_to_unprivileged_venue_manager(): void
    {
        $venue = Venue::factory()->create();
        $user = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
            'system_role' => UserSystemRoleEnum::MANAGER,
        ]);
        $user->createProfile([]);
        $this->actingAs($user);
        $editor = app(VenueRentalPolicyEditor::class);
        $this->assertFalse($editor->canManage($venue));
        $this->assertSame([], $editor->fields($venue));

        $this->expectException(HttpException::class);
        $editor->save($venue, $user, ['rental_policy_enabled' => true]);
    }

    public function test_existing_venue_edit_screen_has_inline_rental_settings(): void
    {
        $this->superadmin();
        $venue = Venue::factory()->create();

        $this->get(EditVenue::getUrl(['record' => $venue]))
            ->assertOk()
            ->assertSee('Принимать заявки на аренду')
            ->assertSee('Минимальные цены площадки')
            ->assertSee('Минимальное время до начала')
            ->assertDontSee('Аренда: не настроена');
    }
    public function test_livewire_edit_save_returns_form_validation_for_paid_zero_price(): void
    {
        $this->superadmin();
        $venue = Venue::factory()->create(['requires_payment' => true]);

        Livewire::test(EditVenue::class, ['record' => $venue->getRouteKey()])
            ->fillForm([
                'rental_policy_enabled' => true,
                'rental_policy_requires_payment' => true,
                'rental_policy_whole_price_rub' => '0',
            ])
            ->call('save')
            ->assertHasFormErrors(['rental_policy_enabled']);

        $this->assertSame(0, VenueBookingPolicy::query()->where('venue_id', $venue->id)->count());
    }

    public function test_livewire_edit_save_returns_form_validation_when_rental_feature_disabled(): void
    {
        $this->superadmin();
        config()->set('features.venue_rental.rental_flow', false);
        $venue = Venue::factory()->create(['requires_payment' => false]);

        Livewire::test(EditVenue::class, ['record' => $venue->getRouteKey()])
            ->fillForm([
                'rental_policy_enabled' => true,
                'rental_policy_requires_payment' => false,
            ])
            ->call('save')
            ->assertHasFormErrors(['rental_policy_enabled']);

        $this->assertSame(0, VenueBookingPolicy::query()->where('venue_id', $venue->id)->count());
    }

    public function test_livewire_edit_save_publishes_valid_paid_rental_policy(): void
    {
        $this->superadmin();
        $venue = Venue::factory()->create(['requires_payment' => true]);

        Livewire::test(EditVenue::class, ['record' => $venue->getRouteKey()])
            ->fillForm([
                'rental_policy_enabled' => true,
                'rental_policy_requires_payment' => true,
                'rental_policy_whole_price_rub' => '1500',
                'rental_policy_minimum_lead_time_minutes' => 0,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $policy = VenueBookingPolicy::query()
            ->where('venue_id', $venue->id)->where('active_marker', true)->firstOrFail();
        $this->assertTrue($policy->is_enabled);
        $this->assertSame(150000, $policy->whole_price_per_step_minor);
    }

}
