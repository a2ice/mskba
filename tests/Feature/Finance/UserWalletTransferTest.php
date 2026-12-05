<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Application\UseCases\CreditWalletHandler;
use App\Modules\Finance\Application\UseCases\EnsureWalletHandler;
use App\Modules\Finance\Application\UseCases\TransferUserWalletBalanceHandler;
use App\Modules\Finance\Domain\Enums\WalletBalanceTypeEnum;
use App\Modules\Finance\Domain\Enums\WalletOperationTypeEnum;
use App\Modules\Finance\Domain\Enums\WalletOwnerTypeEnum;
use App\Modules\Finance\Domain\Exceptions\InsufficientWalletBalanceException;
use App\Modules\Finance\Domain\Exceptions\WalletException;
use App\Modules\Finance\Domain\Models\WalletOperation;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use App\Modules\Notification\Domain\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class UserWalletTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_bonus_transfer_moves_value_atomically_between_user_wallets(): void
    {
        $sender = $this->confirmedUser('sender');
        $recipient = $this->confirmedUser('recipient');
        $wallets = app(EnsureWalletHandler::class);
        $source = $wallets->handle(WalletOwnerTypeEnum::USER, $sender->id);
        $destination = $wallets->handle(WalletOwnerTypeEnum::USER, $recipient->id);

        app(CreditWalletHandler::class)->handle(
            $source,
            WalletBalanceTypeEnum::BONUS,
            100_000,
            WalletOperationTypeEnum::BONUS_GRANT,
            'transfer-source-credit',
        );

        $result = app(TransferUserWalletBalanceHandler::class)->handle(
            $sender,
            $recipient,
            40_000,
            WalletBalanceTypeEnum::BONUS,
            'transfer-1',
        );

        $this->assertFalse($result->replayed);
        $this->assertSame(60_000, $source->refresh()->bonus_balance_minor);
        $this->assertSame(40_000, $destination->refresh()->bonus_balance_minor);
        $this->assertSame(
            [-40_000, 40_000],
            $result->operation->entries->sortBy('id')->pluck('amount_minor')->values()->all(),
        );
        $this->assertSame(100_000, $source->bonus_balance_minor + $destination->bonus_balance_minor);
        $notification = UserNotification::query()->sole();
        $this->assertSame($recipient->id, $notification->user_id);
        $this->assertSame('user', $notification->payload['transfer_origin']);
    }

    public function test_stale_confirmed_recipient_cannot_receive_money_after_anonymization(): void
    {
        $sender = $this->confirmedUser('stale_sender');
        $recipient = $this->confirmedUser('stale_recipient');
        $admin = User::factory()->create([
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
            'status' => UserStatusEnum::CONFIRMED, 'password' => 'password',
        ]);
        $wallets = app(EnsureWalletHandler::class);
        $source = $wallets->handle(WalletOwnerTypeEnum::USER, $sender->id);
        $destination = $wallets->handle(WalletOwnerTypeEnum::USER, $recipient->id);
        app(CreditWalletHandler::class)->handle(
            $source, WalletBalanceTypeEnum::BONUS, 100,
            WalletOperationTypeEnum::BONUS_GRANT, 'stale-source-credit',
        );
        $stale = $recipient->fresh();
        $recipient->delete();
        app(\App\Modules\Identity\Application\UseCases\AdminForceDeleteUserHandler::class)->handle(
            $admin, $recipient->id, $recipient->username, 'password', 'Synthetic fixture anonymization.',
        );

        foreach ([
            fn () => app(TransferUserWalletBalanceHandler::class)->handle(
                $sender, $stale, 10, WalletBalanceTypeEnum::BONUS, 'stale-transfer',
            ),
            fn () => app(CreditWalletHandler::class)->handle(
                $destination, WalletBalanceTypeEnum::BONUS, 10,
                WalletOperationTypeEnum::BONUS_GRANT, 'stale-destination-credit',
            ),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Anonymized recipient received funds.');
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|WalletException) {
                $this->assertSame(0, $destination->fresh()->bonus_balance_minor);
                $this->assertSame(100, $source->fresh()->bonus_balance_minor);
            }
        }
        $this->assertDatabaseCount('wallet_operations', 1);
    }

    public function test_bonus_transfer_is_idempotent(): void
    {
        $sender = $this->confirmedUser('sender');
        $recipient = $this->confirmedUser('recipient');
        $source = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $sender->id);

        app(CreditWalletHandler::class)->handle(
            $source,
            WalletBalanceTypeEnum::BONUS,
            50_000,
            WalletOperationTypeEnum::BONUS_GRANT,
            'idempotent-source-credit',
        );

        $first = app(TransferUserWalletBalanceHandler::class)->handle(
            $sender,
            $recipient,
            10_000,
            WalletBalanceTypeEnum::BONUS,
            'same-transfer',
        );
        $second = app(TransferUserWalletBalanceHandler::class)->handle(
            $sender,
            $recipient,
            10_000,
            WalletBalanceTypeEnum::BONUS,
            'same-transfer',
        );

        $this->assertFalse($first->replayed);
        $this->assertTrue($second->replayed);
        $this->assertSame(40_000, $source->refresh()->bonus_balance_minor);
        $this->assertDatabaseCount('wallet_ledger_entries', 3);
        $this->assertSame(1, UserNotification::query()->where('user_id', $recipient->id)->count());
    }

    public function test_notification_repair_locks_recipient_before_operation_and_is_idempotent(): void
    {
        $sender = $this->confirmedUser('sender');
        $recipient = $this->confirmedUser('recipient');
        $source = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $sender->id);
        app(CreditWalletHandler::class)->handle(
            $source, WalletBalanceTypeEnum::BONUS, 100,
            WalletOperationTypeEnum::BONUS_GRANT, 'notification-order-credit',
        );
        $result = app(TransferUserWalletBalanceHandler::class)->handle(
            $sender, $recipient, 10, WalletBalanceTypeEnum::BONUS, 'notification-order-transfer',
        );
        UserNotification::query()->where('user_id', $recipient->id)->delete();
        $repair = app(\App\Modules\Finance\Application\Services\NotifyWalletTransferRecipient::class);
        $db = \Illuminate\Support\Facades\DB::connection();
        $db->flushQueryLog();
        $db->enableQueryLog();
        try {
            $repair->handle($result->operation, $sender, $recipient, 10, WalletBalanceTypeEnum::BONUS);
            $queries = array_column($db->getQueryLog(), 'query');
        } finally {
            $db->disableQueryLog();
            $db->flushQueryLog();
        }
        // The lock grammar is a no-op on SQLite, but the query order must
        // match PostgreSQL: owner row, operation row, notification.
        $ownerQuery = $operationQuery = null;
        foreach ($queries as $index => $sql) {
            if ($ownerQuery === null && str_contains($sql, 'from "users"')) {
                $ownerQuery = $index;
            }
            if ($operationQuery === null && str_contains($sql, 'from "wallet_operations"')) {
                $operationQuery = $index;
            }
        }
        $this->assertNotNull($ownerQuery);
        $this->assertNotNull($operationQuery);
        $this->assertLessThan($operationQuery, $ownerQuery);
        $repair->handle($result->operation, $sender, $recipient, 10, WalletBalanceTypeEnum::BONUS);
        $this->assertSame(1, UserNotification::query()->where('user_id', $recipient->id)->count());
        $this->assertDatabaseCount('wallet_ledger_entries', 3);
    }

    public function test_insufficient_bonus_rolls_back_transfer(): void
    {
        $sender = $this->confirmedUser('sender');
        $recipient = $this->confirmedUser('recipient');
        $source = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $sender->id);

        app(CreditWalletHandler::class)->handle(
            $source,
            WalletBalanceTypeEnum::BONUS,
            5_000,
            WalletOperationTypeEnum::BONUS_GRANT,
            'small-transfer-source',
        );

        try {
            app(TransferUserWalletBalanceHandler::class)->handle(
                $sender,
                $recipient,
                10_000,
                WalletBalanceTypeEnum::BONUS,
                'too-large-transfer',
            );
            $this->fail('Insufficient transfer must fail.');
        } catch (InsufficientWalletBalanceException) {
            $this->assertSame(5_000, $source->refresh()->bonus_balance_minor);
            $this->assertDatabaseMissing('wallet_operations', ['idempotency_key' => 'too-large-transfer']);
        }
    }

    public function test_real_transfer_is_disabled_by_default(): void
    {
        $sender = $this->confirmedUser('sender');
        $recipient = $this->confirmedUser('recipient');
        $source = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $sender->id);

        app(CreditWalletHandler::class)->handle(
            $source,
            WalletBalanceTypeEnum::REAL,
            20_000,
            WalletOperationTypeEnum::TOP_UP,
            'real-transfer-source',
        );

        $this->expectException(WalletException::class);
        $this->expectExceptionMessage('Переводы основного баланса пока отключены.');

        app(TransferUserWalletBalanceHandler::class)->handle(
            $sender,
            $recipient,
            5_000,
            WalletBalanceTypeEnum::REAL,
            'real-transfer-disabled',
        );
    }

    public function test_transfer_to_same_canonical_identity_is_rejected(): void
    {
        $sender = $this->confirmedUser('sender');
        $alias = User::factory()->create([
            'canonical_user_id' => $sender->id,
            'status' => UserStatusEnum::CONFIRMED->value,
        ]);

        $this->expectException(WalletException::class);
        $this->expectExceptionMessage('Нельзя перевести средства самому себе.');

        app(TransferUserWalletBalanceHandler::class)->handle(
            $sender,
            $alias,
            100,
            WalletBalanceTypeEnum::BONUS,
            'self-transfer',
        );
    }

    public function test_wallet_ui_transfer_creates_finance_notification_only_for_recipient(): void
    {
        $sender = $this->confirmedUser('sender');
        $recipient = $this->confirmedUser('olsen');
        $source = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $sender->id);

        app(CreditWalletHandler::class)->handle(
            $source,
            WalletBalanceTypeEnum::BONUS,
            50_000,
            WalletOperationTypeEnum::BONUS_GRANT,
            'ui-transfer-source',
        );

        $this->actingAs($sender)
            ->post(route('account.wallet.transfers.store'), [
                'recipient_user_id' => $recipient->id,
                'amount' => '125,50',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('account.wallet'))
            ->assertSessionHas('status');

        $destination = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $recipient->id);
        $this->assertSame(37_450, $source->refresh()->bonus_balance_minor);
        $this->assertSame(12_550, $destination->refresh()->bonus_balance_minor);

        $notification = UserNotification::query()->sole();
        $this->assertSame($recipient->id, $notification->user_id);
        $this->assertSame(UserNotificationTypeEnum::FINANCE, $notification->type);
        $this->assertStringContainsString('@sender', $notification->body);
        $this->assertStringContainsString('125,50 ₽', $notification->body);
        $this->assertSame('system', $notification->payload['delivery_category']);
        $this->assertSame('user', $notification->payload['transfer_origin']);

        $this->actingAs($sender)
            ->get(route('account.wallet'))
            ->assertOk()
            ->assertSee('→ @olsen');

        $this->actingAs($recipient)
            ->get(route('account.wallet'))
            ->assertOk()
            ->assertSee('← @sender');
    }

    public function test_wallet_recipient_predictive_search_respects_discoverability_and_searches_nickname(): void
    {
        $sender = $this->confirmedUser('sender');
        $visible = $this->confirmedUser('olsen');
        $hidden = $this->confirmedUser('olsen_hidden');

        $visible->privacySettings()->updateOrCreate(
            ['type' => UserPrivacySettingTypeEnum::DISCOVERABILITY],
            ['visibility' => UserPrivacyVisibilityEnum::EVERYONE],
        );
        $hidden->privacySettings()->updateOrCreate(
            ['type' => UserPrivacySettingTypeEnum::DISCOVERABILITY],
            ['visibility' => UserPrivacyVisibilityEnum::NOBODY],
        );

        $response = $this->actingAs($sender)
            ->getJson(route('account.wallet.transfer-recipients', ['q' => 'ols']))
            ->assertOk();

        $candidateIds = collect($response->json('candidates'))->pluck('id')->map('intval')->all();

        $this->assertContains($visible->id, $candidateIds);
        $this->assertNotContains($hidden->id, $candidateIds);
        $this->assertNotContains($sender->id, $candidateIds);
    }

    public function test_wallet_recipient_search_filters_unconfirmed_users_before_limit(): void
    {
        $sender = $this->confirmedUser('sender');

        foreach (range(1, 12) as $index) {
            $user = User::factory()->create([
                'username' => sprintf('olg_%02d_login', $index),
                'status' => UserStatusEnum::UNCONFIRMED->value,
            ]);
            $user->forceFill(['nickname' => sprintf('olg_%02d', $index)])->save();
        }

        $recipient = $this->confirmedUser('olgitaa');
        $recipient->forceFill(['username' => 'olg_99_login'])->save();
        $recipient->privacySettings()->updateOrCreate(
            ['type' => UserPrivacySettingTypeEnum::DISCOVERABILITY],
            ['visibility' => UserPrivacyVisibilityEnum::EVERYONE],
        );

        $response = $this->actingAs($sender)
            ->getJson(route('account.wallet.transfer-recipients', ['q' => 'olg']))
            ->assertOk();

        $candidateIds = collect($response->json('candidates'))->pluck('id')->map('intval')->all();

        $this->assertContains($recipient->id, $candidateIds);
        $this->assertCount(1, $candidateIds);
    }

    public function test_wallet_recipient_predictive_search_respects_selected_users_discoverability(): void
    {
        $sender = $this->confirmedUser('sender');
        $otherViewer = $this->confirmedUser('other');
        $selected = $this->confirmedUser('selected_recipient');

        $setting = $selected->privacySettings()->updateOrCreate(
            ['type' => UserPrivacySettingTypeEnum::DISCOVERABILITY],
            ['visibility' => UserPrivacyVisibilityEnum::SELECTED_USERS],
        );
        $setting->allowedUsers()->sync([$sender->id]);

        $this->actingAs($sender)
            ->getJson(route('account.wallet.transfer-recipients', ['q' => 'selected']))
            ->assertOk()
            ->assertJsonFragment(['id' => $selected->id]);

        $otherResponse = $this->actingAs($otherViewer)
            ->getJson(route('account.wallet.transfer-recipients', ['q' => 'selected']))
            ->assertOk();

        $this->assertNotContains(
            $selected->id,
            collect($otherResponse->json('candidates'))->pluck('id')->map('intval')->all(),
        );
    }

    public function test_wallet_transfer_cannot_bypass_recipient_discoverability_with_crafted_user_id(): void
    {
        $sender = $this->confirmedUser('sender');
        $hidden = $this->confirmedUser('hidden_recipient');
        $source = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $sender->id);

        $hidden->privacySettings()->updateOrCreate(
            ['type' => UserPrivacySettingTypeEnum::DISCOVERABILITY],
            ['visibility' => UserPrivacyVisibilityEnum::NOBODY],
        );

        app(CreditWalletHandler::class)->handle(
            $source,
            WalletBalanceTypeEnum::BONUS,
            50_000,
            WalletOperationTypeEnum::BONUS_GRANT,
            'hidden-recipient-source',
        );

        $this->actingAs($sender)
            ->post(route('account.wallet.transfers.store'), [
                'recipient_user_id' => $hidden->id,
                'amount' => '100',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('transfer');

        $this->assertSame(50_000, $source->refresh()->bonus_balance_minor);
        $this->assertSame(
            0,
            WalletOperation::query()->where('type', WalletOperationTypeEnum::USER_TRANSFER->value)->count(),
        );
    }

    public function test_wallet_page_uses_shared_predictive_user_picker_for_transfer_recipient(): void
    {
        $sender = $this->confirmedUser('sender');

        $this->actingAs($sender)
            ->get(route('account.wallet'))
            ->assertOk()
            ->assertSee('data-entity-predictive-search', false)
            ->assertSee('name="recipient_user_id"', false)
            ->assertSee(route('account.wallet.transfer-recipients'), false)
            ->assertSee('Для перевода доступны только подтверждённые пользователи, разрешившие находить себя в поиске.');
    }

    public function test_wallet_horizontal_form_rows_use_shared_top_alignment_pattern(): void
    {
        $user = $this->confirmedUser('sender');

        $this->actingAs($user)
            ->get(route('account.wallet'))
            ->assertOk()
            ->assertSee('account-wallet__transfer-form form-row--top', false)
            ->assertSee('form-row__action', false);
    }

    public function test_notification_failure_does_not_turn_committed_transfer_into_500(): void
    {
        $sender = $this->confirmedUser('sender');
        $recipient = $this->confirmedUser('recipient');
        $source = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $sender->id);

        app(CreditWalletHandler::class)->handle(
            $source,
            WalletBalanceTypeEnum::BONUS,
            50_000,
            WalletOperationTypeEnum::BONUS_GRANT,
            'notification-failure-source',
        );

        \Illuminate\Support\Facades\DB::statement(<<<'SQL'
            CREATE TRIGGER reject_finance_notification
            BEFORE INSERT ON user_notifications
            WHEN NEW.type = 'finance'
            BEGIN
                SELECT RAISE(FAIL, 'finance notification rejected');
            END
        SQL);

        $this->actingAs($sender)
            ->post(route('account.wallet.transfers.store'), [
                'recipient_user_id' => $recipient->id,
                'amount' => '100',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('account.wallet'))
            ->assertSessionHas('status')
            ->assertSessionHas('warning');

        $destination = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $recipient->id);

        $this->assertSame(40_000, $source->refresh()->bonus_balance_minor);
        $this->assertSame(10_000, $destination->refresh()->bonus_balance_minor);
        $this->assertDatabaseCount('user_notifications', 0);
        $this->assertSame(
            1,
            WalletOperation::query()->where('type', WalletOperationTypeEnum::USER_TRANSFER->value)->count(),
        );
    }

    public function test_superadmin_can_grant_arbitrary_bonus_more_than_once_with_current_password(): void
    {
        $superadmin = $this->confirmedUser('superadmin', UserSystemRoleEnum::SUPERADMIN);
        $superadmin->forceFill(['password' => 'StrongPass123!'])->save();

        $this->actingAs($superadmin)
            ->get(route('account.wallet'))
            ->assertOk()
            ->assertSee('Начислить бонусы')
            ->assertSee('Текущий пароль superadmin')
            ->assertSee('type="number"', false)
            ->assertSee('min="0.01"', false)
            ->assertSee('max="999999999.99"', false)
            ->assertSee('step="0.01"', false);

        $this->actingAs($superadmin)
            ->post(route('account.wallet.bonus-grants.store'), [
                'grant_amount' => '1 234,56',
                'grant_password' => 'StrongPass123!',
                'grant_idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('account.wallet'))
            ->assertSessionHas('status');

        $this->actingAs($superadmin)
            ->post(route('account.wallet.bonus-grants.store'), [
                'grant_amount' => '765,44',
                'grant_password' => 'StrongPass123!',
                'grant_idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('account.wallet'))
            ->assertSessionHas('status');

        $wallet = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $superadmin->id);
        $this->assertSame(200_000, $wallet->bonus_balance_minor);
        $this->assertSame(
            2,
            WalletOperation::query()->where('type', WalletOperationTypeEnum::BONUS_GRANT->value)->count(),
        );
    }

    public function test_superadmin_bonus_grant_rejects_invalid_amount_without_financial_operation(): void
    {
        $superadmin = $this->confirmedUser('superadmin', UserSystemRoleEnum::SUPERADMIN);
        $superadmin->forceFill(['password' => 'StrongPass123!'])->save();

        $this->actingAs($superadmin)
            ->post(route('account.wallet.bonus-grants.store'), [
                'grant_amount' => 'рллрлорл',
                'grant_password' => 'StrongPass123!',
                'grant_idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('grant_amount');

        $this->assertDatabaseCount('wallet_operations', 0);
        $this->assertDatabaseCount('wallet_ledger_entries', 0);
        $this->assertDatabaseCount('wallets', 0);
    }

    public function test_superadmin_bonus_grant_requires_correct_current_password(): void
    {
        $superadmin = $this->confirmedUser('superadmin', UserSystemRoleEnum::SUPERADMIN);
        $superadmin->forceFill(['password' => 'StrongPass123!'])->save();

        $this->actingAs($superadmin)
            ->post(route('account.wallet.bonus-grants.store'), [
                'grant_amount' => '500',
                'grant_password' => 'WrongPass123!',
                'grant_idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('grant_password');

        $this->assertDatabaseCount('wallet_operations', 0);
        $this->assertDatabaseCount('wallet_ledger_entries', 0);
    }

    public function test_superadmin_bonus_grant_is_idempotent_for_same_request_key(): void
    {
        $superadmin = $this->confirmedUser('superadmin', UserSystemRoleEnum::SUPERADMIN);
        $superadmin->forceFill(['password' => 'StrongPass123!'])->save();
        $key = (string) Str::uuid();

        foreach ([1, 2] as $attempt) {
            $this->actingAs($superadmin)
                ->post(route('account.wallet.bonus-grants.store'), [
                    'grant_amount' => '250',
                    'grant_password' => 'StrongPass123!',
                    'grant_idempotency_key' => $key,
                ])
                ->assertRedirect(route('account.wallet'));
        }

        $wallet = app(EnsureWalletHandler::class)->handle(WalletOwnerTypeEnum::USER, $superadmin->id);
        $this->assertSame(25_000, $wallet->bonus_balance_minor);
        $this->assertSame(
            1,
            WalletOperation::query()->where('type', WalletOperationTypeEnum::BONUS_GRANT->value)->count(),
        );
    }

    public function test_regular_user_cannot_use_superadmin_bonus_grant(): void
    {
        $user = $this->confirmedUser('regular');
        $user->forceFill(['password' => 'StrongPass123!'])->save();

        $this->actingAs($user)
            ->post(route('account.wallet.bonus-grants.store'), [
                'grant_amount' => '500',
                'grant_password' => 'StrongPass123!',
                'grant_idempotency_key' => (string) Str::uuid(),
            ])
            ->assertForbidden();
    }

    private function confirmedUser(string $nickname, UserSystemRoleEnum $role = UserSystemRoleEnum::USER): User
    {
        $user = User::factory()->create([
            'username' => $nickname.'_login',
            'status' => UserStatusEnum::CONFIRMED->value,
            'system_role' => $role->value,
        ]);
        $user->forceFill(['nickname' => $nickname])->save();

        return $user->refresh();
    }
}
