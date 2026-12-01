<?php

namespace Tests\Feature\Contract;

use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum;
use App\Modules\Contract\Domain\Models\Contract;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Domain\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AccountContractsWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function membership(
        User $user,
        Venue $venue,
        ContractStatusEnum $status = ContractStatusEnum::ACTIVE,
        array $permissions = [VenuePermissionEnum::VIEW],
    ): Contract {
        $contract = Contract::query()->create([
            'family' => ContractFamilyEnum::MEMBERSHIP,
            'status' => $status,
            'number' => 'VENUE-'.$venue->id.'-'.$user->id,
            'starts_at' => now()->subDay(),
            'assigner' => UserParticipationRoleAssignerEnum::OTHER,
        ]);
        $contract->membership()->create([
            'scope_type' => ContractMembershipScopeTypeEnum::VENUE,
            'scope_id' => $venue->id,
            'user_id' => $user->id,
            'access_level' => VenueMembershipAccessLevelEnum::MANAGER->value,
        ]);
        $contract->permissions()->createMany(array_map(
            static fn (VenuePermissionEnum $p): array => ['permission' => $p->value],
            $permissions,
        ));

        return $contract;
    }

    public function test_contract_collection_filters_by_scope_and_status_without_leaking_other_users(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $other = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $mine = Venue::factory()->create(['name' => 'Моя арена']);
        $hidden = Venue::factory()->create(['name' => 'Секретная чужая арена']);
        $this->membership($user, $mine, ContractStatusEnum::ACTIVE);
        $this->membership($other, $hidden);

        $this->actingAs($user)
            ->get(route('account.contracts', ['type' => 'venue', 'status' => 'active']))
            ->assertOk()->assertSee('Моя арена')
            ->assertDontSee('Секретная чужая арена')
            ->assertSee('Все контракты')->assertSee('Площадки');

        $this->get(route('account.contracts', ['status' => 'inactive']))
            ->assertOk()->assertSee('Контрактов с такими параметрами нет.');

        $this->get(route('account.contracts', ['type' => 'bad-type']))
            ->assertStatus(302)->assertSessionHasErrors('type');
    }

    public function test_app_contracts_are_flat_and_include_owned_claims_with_contextual_filters(): void
    {
        config(['themes.active' => 'mskba_app']);
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $this->withoutVite();

        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $other = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = Venue::factory()->create(['name' => 'Моя арена по контракту']);
        $pending = Venue::factory()->create(['name' => 'Моя заявка на арену']);
        $foreign = Venue::factory()->create(['name' => 'Чужая закрытая заявка']);
        $contract = $this->membership($user, $venue);
        foreach ([[$user, $pending], [$other, $foreign]] as [$owner, $claimVenue]) {
            \App\Modules\Venue\Domain\Models\VenueOwnershipClaim::query()->create([
                'venue_id' => $claimVenue->id,
                'applicant_user_id' => $owner->id,
                'status' => \App\Modules\Venue\Domain\Enums\VenueOwnershipClaimStatusEnum::PENDING,
                'active_marker' => true,
                'submitted_at' => now(),
                'evidence' => 'Тестовое основание управления площадкой',
            ]);
        }

        $html = $this->actingAs($user)->get(route('account.contracts'))->assertOk()
            ->assertSee('Моя арена по контракту')->assertSee('Моя заявка на арену')
            ->assertSee('Контракт действует')->assertSee('Заявка на рассмотрении')
            ->assertSee('бессрочно')->assertDontSee('До бессрочно')
            ->assertDontSee('Чужая закрытая заявка')->getContent();
        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($doc);
        $this->assertSame(2, $xpath->query('//form[@data-unified-contract-filters]//select[@name="type"]/option')->length);
        $this->assertSame(3, $xpath->query('//nav[@aria-label="Разделы аккаунта"]//a[@href="'.route('account.contracts').'"]')->length);
        $this->assertSame(0, $xpath->query('//nav[@aria-label="Разделы аккаунта"]//a[@href="'.route('account.contracts.venues').'"]')->length);

        $this->get(route('account.contracts', ['type' => 'venue', 'status' => 'pending']))
            ->assertOk()->assertSee('Моя заявка на арену')->assertDontSee('Моя арена по контракту');
        $this->get(route('account.contracts.venues'))
            ->assertRedirect(route('account.contracts', ['type' => 'venue']));
        $this->get(route('account.contracts.show', $contract->id))
            ->assertOk()->assertSee('Моя арена по контракту')->assertSee('Полномочия и заявки площадки');
    }

    public function test_venue_cards_filter_and_modal_show_all_permission_codes_with_only_granted_checked(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $hall = Venue::factory()->create([
            'name' => 'Зал Сокол',
            'type' => VenueTypeEnum::SPORTS_HALL,
            'status' => VenueStatusEnum::CONFIRMED,
        ]);
        $this->membership($user, $hall, ContractStatusEnum::ACTIVE, [
            VenuePermissionEnum::VIEW,
            VenuePermissionEnum::MANAGE_GROUP_OFFERS,
        ]);

        $this->actingAs($user)->get(route('account.contracts.venues', [
            'q' => 'Сокол', 'specialization' => 'sports_hall', 'status' => 'active',
        ]))->assertOk()->assertSee('Зал Сокол')
            ->assertSee('data-contract-dialog-open', false)
            ->assertSee('Управление промокодами площадки')
            ->assertSee('venue.group-offers.manage')
            ->assertSee('is-granted', false)
            ->assertSee('is-disabled', false)
            ->assertSee(route('account.venues.group-offers.index', ['venue' => $hall->id]), false)
            ->assertSee('href="'.route('venues.show', $hall->routeIdentifier()).'"', false)
            ->assertDontSee('href="'.route('account.venues.show', $hall->routeIdentifier()).'"', false);

        $this->get(route('account.contracts.venues', ['specialization' => 'school']))
            ->assertOk()->assertDontSee('Зал Сокол');
        $this->get(route('account.venues'))->assertRedirect(route('account.contracts.venues'));
        $this->get(route('account.venues.show', $hall->routeIdentifier()))
            ->assertRedirect(route('account.contracts.venues'));
    }

    public function test_active_edit_contract_links_to_account_editor_but_view_only_contract_does_not(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $editable = Venue::factory()->create(['name' => 'Зал редактирования', 'status' => VenueStatusEnum::CONFIRMED]);
        $viewOnly = Venue::factory()->create(['name' => 'Зал просмотра', 'status' => VenueStatusEnum::CONFIRMED]);
        $this->membership($user, $editable, ContractStatusEnum::ACTIVE, [VenuePermissionEnum::EDIT]);
        $this->membership($user, $viewOnly, ContractStatusEnum::ACTIVE, [VenuePermissionEnum::VIEW]);

        $this->actingAs($user)->get(route('account.contracts.venues'))->assertOk()
            ->assertSee('href="'.route('account.venues.edit', $editable->routeIdentifier()).'"', false)
            ->assertDontSee('href="'.route('account.venues.edit', $viewOnly->routeIdentifier()).'"', false)
            ->assertDontSee('href="'.route('account.venues.show', $editable->routeIdentifier()).'"', false);
    }

    public function test_inactive_contract_is_listed_but_never_grants_green_permissions(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = Venue::factory()->create(['name' => 'Арена бывшего доступа']);
        $this->membership($user, $venue, ContractStatusEnum::INACTIVE, [VenuePermissionEnum::EDIT]);

        $this->actingAs($user)->get(route('account.contracts.venues', ['status' => 'inactive']))
            ->assertOk()->assertSee('Арена бывшего доступа')
            ->assertSee('Контракт прекращён')
            ->assertSee('account-contracts-workspace__status is-danger', false)
            ->assertSee('Редактирование')
            ->assertDontSee('is-granted', false);
        $this->get(route('account.contracts.venues', ['status' => 'active']))
            ->assertOk()->assertDontSee('Арена бывшего доступа');
    }

    public function test_venues_and_contracts_require_login_and_do_not_include_unrelated_venues(): void
    {
        $mine = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $stranger = User::factory()->create();
        $venue = Venue::factory()->create(['name' => 'Чужая защищенная площадка']);
        $this->membership($stranger, $venue);

        $this->get(route('account.contracts'))->assertRedirect(route('login'));
        $this->get(route('account.contracts.venues'))->assertRedirect(route('login'));
        $this->actingAs($mine)->get(route('account.contracts.venues'))
            ->assertOk()->assertDontSee('Чужая защищенная площадка');
    }
}
