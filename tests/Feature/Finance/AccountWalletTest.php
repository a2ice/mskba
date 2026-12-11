<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Application\UseCases\CreditWalletHandler;
use App\Modules\Finance\Application\UseCases\EnsureWalletHandler;
use App\Modules\Finance\Domain\Enums\WalletBalanceTypeEnum;
use App\Modules\Finance\Domain\Enums\WalletOperationTypeEnum;
use App\Modules\Finance\Domain\Enums\WalletOwnerTypeEnum;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AccountWalletTest extends TestCase
{
    use RefreshDatabase;

    public function test_wallet_page_shows_zero_balance_without_creating_wallet_on_read(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('account.wallet'))
            ->assertOk()
            ->assertViewHas('walletExists', false)
            ->assertViewHas('totalBalanceMinor', 0)
            ->assertViewHas('operations', [])
            ->assertSee('0,00 ₽');

        $this->assertDatabaseCount('wallets', 0);
    }

    public function test_wallet_overview_is_canonical_and_does_not_expose_another_wallet(): void
    {
        $user = User::factory()->create();
        $alias = User::factory()->create(['canonical_user_id' => $user->id]);
        $other = User::factory()->create();
        $wallet = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $user->id);
        $otherWallet = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $other->id);
        $credits = app(CreditWalletHandler::class);

        $real = $credits->handle(
            $wallet, WalletBalanceTypeEnum::REAL, 100_000,
            WalletOperationTypeEnum::TOP_UP, 'wallet-overview-topup', $user->id,
        );
        $bonus = $credits->handle(
            $wallet, WalletBalanceTypeEnum::BONUS, 25_000,
            WalletOperationTypeEnum::REFERRAL_REWARD, 'wallet-overview-referral',
            null, 'referral', 'wallet-overview-invite',
        );
        $credits->handle(
            $otherWallet, WalletBalanceTypeEnum::REAL, 98_765,
            WalletOperationTypeEnum::TOP_UP, 'wallet-overview-other', $other->id,
        );

        foreach ([$user, $alias] as $viewer) {
            $response = $this->actingAs($viewer)
                ->get(route('account.wallet'))
                ->assertOk()
                ->assertViewHas('walletExists', true)
                ->assertViewHas('totalBalanceMinor', 125_000)
                ->assertViewHas('realBalanceMinor', 100_000)
                ->assertViewHas('bonusBalanceMinor', 25_000)
                ->assertSee('1 250,00 ₽')
                ->assertSee('1 000,00 ₽')
                ->assertSee('250,00 ₽')
                ->assertSee('+1 000,00 ₽')
                ->assertSee('+250,00 ₽');

            $operations = collect($response->viewData('operations'))->keyBy('id');
            $this->assertCount(2, $operations);
            $this->assertSame(100_000, $operations[$real->id]['realDeltaMinor']);
            $this->assertSame(25_000, $operations[$bonus->id]['bonusDeltaMinor']);
        }

        $this->assertDatabaseCount('wallets', 2);
    }

    public function test_account_menu_contains_wallet_link(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('account'))
            ->assertOk()
            ->assertSee('Кошелёк')
            ->assertSee(route('account.wallet'), false);
    }
}
