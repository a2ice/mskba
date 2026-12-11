<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Domain\Enums\Participation\PlayerBodyTypeEnum;
use App\Modules\Identity\Domain\Enums\UserGenderEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleStatusEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Team\Domain\Enums\TeamMemberTypeEnum;
use App\Modules\Team\Domain\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AccountPlayerCharacterStageTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_player_team_home_colors_are_exposed_to_character_configurator(): void
    {
        $user = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $user->profile()->create(['gender' => UserGenderEnum::MALE]);
        $user->participationRoles(false)->create([
            'role' => UserParticipationRoleEnum::PLAYER,
            'status' => UserParticipationRoleStatusEnum::ACTIVE,
            'assigned_at' => now(),
            'assigned_by' => $user->id,
            'assigner' => UserParticipationRoleAssignerEnum::USER,
        ]);

        $this->actingAs($user)->post(route('teams.store'), [
            'name' => 'Альфа',
            'sport_types' => ['basketball'],
            'creator_sport_roles' => [TeamMemberTypeEnum::PLAYER->value],
        ])->assertRedirect()->assertSessionHasNoErrors();

        Team::query()->where('name', 'Альфа')->firstOrFail()->update([
            'colors' => [
                'home_primary' => '#c55a02',
                'home_secondary' => '#21fd75',
            ],
        ]);

        $this->post(route('teams.store'), [
            'name' => 'Аа без цветов',
            'sport_types' => ['basketball'],
            'creator_sport_roles' => [TeamMemberTypeEnum::PLAYER->value],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->get(route('account.participation-role', UserParticipationRoleEnum::PLAYER->value))
            ->assertOk()
            ->assertSee('data-player-character-team', false)
            ->assertSee('data-team-name="Альфа"', false)
            ->assertSee('data-uniform-primary="#c55a02"', false)
            ->assertSee('data-uniform-accent="#21fd75"', false)
            ->assertSee('data-team-name="Аа без цветов"', false)
            ->assertSee('У команды не установлены домашние цвета. Используются штатные цвета формы.', false);
    }
}
