<?php

declare(strict_types=1);

/** Disposable PostgreSQL CI only. */
use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Application\UseCases\AdminForceDeleteUserHandler;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserTrustGrantResult;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('app.env') !== 'testing'
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'mskba_rbac_ci'
    || config('database.connections.pgsql.host') !== '127.0.0.1') {
    throw new RuntimeException('Refusing to run outside disposable CI PostgreSQL.');
}

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException('PostgreSQL deletion lifecycle: '.$message);
    }
};

$admin = User::factory()->create([
    'username' => 'ci_deletion_admin',
    'password' => 'Secret#pass123',
    'system_role' => UserSystemRoleEnum::SUPERADMIN,
    'status' => UserStatusEnum::CONFIRMED,
]);
$target = User::factory()->create(['username' => 'ci_deletion_target']);
$target->forceFill(['nickname' => 'ci_deletion_nickname'])->save();
$target->createProfile([]);
$contact = $target->contacts()->create([
    'type' => ContactTypeEnum::EMAIL,
    'value' => 'ci-deletion-target@example.org',
    'verified_at' => now(),
]);
// Exercise trust deletion via the real production handler, not a raw FK cascade.
$other = User::factory()->create(['username' => 'ci_trust_other']);
$third = User::factory()->create(['username' => 'ci_trust_third']);
$edge = static function (User $owner, User $trusted): int {
    return DB::table('user_trust_connections')->insertGetId([
        'owner_user_id' => $owner->id, 'trusted_user_id' => $trusted->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
};
$record = static function (int $connection, User $actor): int {
    return DB::table('user_trust_connection_events')->insertGetId([
        'connection_id' => $connection, 'actor_user_id' => $actor->id,
        'action' => 'granted', 'event_key' => 'fixture:1',
        'source_type' => 'event_invitation', 'source_id' => 42,
        'reason' => 'Acceptance', 'occurred_at' => now(),
    ]);
};
$outgoing = $edge($target, $other);
$incoming = $edge($other, $target);
$unrelated = $edge($other, $third);
$record($outgoing, $target);
$record($incoming, $other);
$unrelatedEvent = $record($unrelated, $target);
// Check production PostgreSQL constraints separately from SQLite feature tests.
foreach ([
    'self-edge' => [fn () => $edge($other, $other), '23514'],
    'duplicate directed edge' => [fn () => $edge($target, $other), '23505'],
    'duplicate provenance key' => [fn () => $record($outgoing, $target), '23505'],
] as $case => [$attempt, $sqlstate]) {
    try {
        DB::transaction($attempt);
        throw new RuntimeException('Trust storage accepted invalid '.$case);
    } catch (QueryException $exception) {
        $assert((string) ($exception->errorInfo[0] ?? $exception->getCode()) === $sqlstate, 'unexpected trust constraint error: '.$case);
    }
}
// Exercise the real internal lifecycle on production PostgreSQL before deletion.
$lifecycle = app(UserTrustConnectionLifecycle::class);
$assert($lifecycle->inspect($target, $other)?->hasRecordedConnection === true, 'missing trust snapshot');
$assert($lifecycle->remove($target, $other), 'trust removal failed');
$assert(! $lifecycle->remove($target, $other), 'trust removal was not idempotent');
$assert($lifecycle->inspect($target, $other)?->hasRemoval === true, 'missing removal evidence');
$assert($lifecycle->inspect($other, $target)?->hasRecordedConnection === true, 'reverse direction changed');
$assert(DB::table('user_trust_connection_events')->where('connection_id', $outgoing)->count() === 2, 'removal history not preserved');
// The writer is deliberately not connected to a real invitation yet.
$grantA = User::factory()->create(['username' => 'ci_trust_grant_a']);
$grantB = User::factory()->create(['username' => 'ci_trust_grant_b']);
$grant = fn (int $source) => DB::transaction(fn () => $lifecycle->recordValidatedEventAcceptance($grantA, $grantB, $source));
$assert($grant(98701) === UserTrustGrantResult::Recorded, 'mutual grant storage failed');
$assert($grant(98701) === UserTrustGrantResult::AlreadyRecorded, 'mutual grant replay failed');
$assert(DB::table('user_trust_connection_events')->where('source_type', 'event_invitation')->where('source_id', 98701)->count() === 2, 'mutual grant provenance not atomic');
$assert($lifecycle->remove($grantA, $grantB), 'mutual grant removal failed');
$assert($grant(98702) === UserTrustGrantResult::Suppressed, 'removed trust was recreated');
$assert($lifecycle->inspect($grantB, $grantA)?->hasRecordedConnection === true, 'reverse grant was removed');
// Block suppression on an existing pair: real PostgreSQL transactional
// storage, not a production hook. Unblocking cannot restore tombstones.
DB::transaction(function () use ($grantA, $grantB, $lifecycle, $assert): void {
    DB::table('direct_message_blocks')->insert([
        'blocker_user_id' => $grantA->id, 'blocked_user_id' => $grantB->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $assert($lifecycle->recordExistingPersonalBlock($grantA, $grantB) === 1, 'block did not tombstone remaining direction');
    $assert($lifecycle->recordExistingPersonalBlock($grantA, $grantB) === 0, 'block replay was not idempotent');
});
DB::table('direct_message_blocks')->where('blocker_user_id', $grantA->id)->where('blocked_user_id', $grantB->id)->delete();
$assert($lifecycle->inspect($grantB, $grantA)?->hasRemoval === true, 'unblock restored trust');
$assert($grant(98703) === UserTrustGrantResult::Suppressed, 'unblock allowed silent regrant');
$target->forceFill(['status' => UserStatusEnum::CONFIRMED])->save();
$sender = User::factory()->create(['username' => 'ci_wallet_sender', 'status' => UserStatusEnum::CONFIRMED]);
$wallets = app(\App\Modules\Finance\Application\UseCases\EnsureWalletHandler::class);
$ownerType = \App\Modules\Finance\Domain\Enums\WalletOwnerTypeEnum::USER;
$sourceWallet = $wallets->handle($ownerType, $sender->id);
$targetWallet = $wallets->handle($ownerType, $target->id);
$credit = app(\App\Modules\Finance\Application\UseCases\CreditWalletHandler::class);
$bonus = \App\Modules\Finance\Domain\Enums\WalletBalanceTypeEnum::BONUS;
$grantType = \App\Modules\Finance\Domain\Enums\WalletOperationTypeEnum::BONUS_GRANT;
$credit->handle($sourceWallet, $bonus, 100, $grantType, 'ci-wallet-sender-fixture');
$transfer = app(\App\Modules\Finance\Application\UseCases\TransferUserWalletBalanceHandler::class);
$staleRecipient = $target->fresh();
$config = config('database.connections.pgsql');
config(['database.connections.wallet_peer' => $config]);
$walletPeer = DB::connection('wallet_peer');
$walletPeer->beginTransaction();
try {
    // The second connection holds the exact lock used by account anonymization.
    $walletPeer->table('users')->where('id', $target->id)->lockForUpdate()->first();
    DB::statement("SET lock_timeout = '500ms'");
    foreach ([
        fn () => $credit->handle($targetWallet, $bonus, 10, $grantType, 'ci-wallet-locked-credit'),
        fn () => $transfer->handle($sender, $staleRecipient, 10, $bonus, 'ci-wallet-locked-transfer'),
    ] as $attempt) {
        try {
            $attempt();
            throw new RuntimeException('Wallet writer bypassed the user lifecycle lock.');
        } catch (QueryException $exception) {
            $assert((string) ($exception->errorInfo[0] ?? $exception->getCode()) === '55P03', 'unexpected wallet lock error');
        }
    }
} finally {
    DB::statement('RESET lock_timeout');
    $walletPeer->rollBack();
    DB::disconnect('wallet_peer');
}
$assert($targetWallet->fresh()->bonus_balance_minor === 0, 'locked recipient balance changed');
$assert($sourceWallet->fresh()->bonus_balance_minor === 100, 'locked sender balance changed');

$target->delete();

config(['database.connections.deletion_peer' => config('database.connections.pgsql')]);
$peer = DB::connection('deletion_peer');
$handler = app(AdminForceDeleteUserHandler::class);
$peer->beginTransaction();
try {
    // Retaining user and business rows no longer requires a global write
    // barrier over unrelated polymorphic tables.
    $peer->statement('LOCK TABLE wallets IN ROW EXCLUSIVE MODE');
    $handler->handle($admin, $target->id, $target->username, 'Secret#pass123', 'Проверка обезличивания.');
} finally {
    $peer->rollBack();
    DB::disconnect('deletion_peer');
}

$deleted = User::withTrashed()->findOrFail($target->id);
foreach ([
    fn () => $credit->handle($targetWallet, $bonus, 10, $grantType, 'ci-wallet-anonymized-credit'),
    fn () => $transfer->handle($sender, $staleRecipient, 10, $bonus, 'ci-wallet-anonymized-transfer'),
] as $attempt) {
    try {
        $attempt();
        throw new RuntimeException('Anonymized user received funds.');
    } catch (\App\Modules\Finance\Domain\Exceptions\WalletException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
        $assert($targetWallet->fresh()->bonus_balance_minor === 0, 'anonymized wallet balance changed');
        $assert($sourceWallet->fresh()->bonus_balance_minor === 100, 'sender balance changed after rejected transfer');
    }
}

$assert($deleted->trashed() && $deleted->isAnonymized(), 'target ID or marker was not retained');
$assert($deleted->username === 'deleted_'.$target->id && $deleted->password === null, 'identity was not scrubbed');
$assert(DB::table('contacts')->where('id', $contact->id)->where('value', 'deleted_'.$contact->id)->whereNull('verified_at')->exists(), 'contact was not scrubbed');
// Anonymization retains history but cannot make either endpoint available.
$assert($lifecycle->inspect($target, $other) === null, 'stale anonymized owner exposed trust');
$assert($lifecycle->inspect($other, $deleted) === null, 'anonymized recipient exposed trust');
$assert(DB::transaction(fn () => $lifecycle->recordValidatedEventAcceptance($target, $other, 98704)) === UserTrustGrantResult::Unavailable, 'anonymized owner recorded new trust');
$assert(DB::transaction(fn () => $lifecycle->recordValidatedEventAcceptance($other, $deleted, 98705)) === UserTrustGrantResult::Unavailable, 'anonymized recipient recorded new trust');
$assert(! DB::table('user_trust_connection_events')->where('source_type', 'event_invitation')->whereIn('source_id', [98704, 98705])->exists(), 'anonymized pair created new provenance');
$assert(DB::table('user_trust_connections')->whereIn('id', [$outgoing, $incoming])->count() === 2, 'target trust directions were removed');
$assert(DB::table('user_trust_connections')->whereIn('id', [$outgoing, $incoming])->whereNull('removed_at')->count() === 0, 'target trust direction was not suppressed');
$assert(DB::table('user_trust_connection_events')->whereIn('connection_id', [$outgoing, $incoming])->count() === 4, 'target trust history or suppression was lost');
$assert(DB::table('user_trust_connections')->where('id', $unrelated)->exists(), 'unrelated trust was deleted');
$assert(DB::table('user_trust_connection_events')->where('id', $unrelatedEvent)->where('actor_user_id', $target->id)->exists(), 'unrelated trust provenance was changed');
foreach ([
    fn () => DB::table('users')->where('id', $target->id)->update(['deleted_at' => null]),
    fn () => DB::table('users')->where('id', $target->id)->update(['anonymized_at' => null]),
    fn () => DB::table('users')->where('id', $target->id)->delete(),
    fn () => User::factory()->create(['username' => 'DELETED_999999']),
] as $attempt) {
    try {
        DB::transaction($attempt);
        throw new RuntimeException('Anonymized identity guard did not reject mutation.');
    } catch (QueryException $exception) {
        $assert((string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23514', 'unexpected anonymization guard error');
    }
}
foreach (['ci_deletion_target', 'ci_deletion_nickname'] as $identifier) {
    $assert(DB::table('reserved_usernames')->where('identifier', $identifier)->exists(), 'identifier not reserved: '.$identifier);
    try {
        User::factory()->create(['username' => strtoupper($identifier)]);
        throw new RuntimeException('Reserved identifier was reassigned.');
    } catch (QueryException $exception) {
        $assert((string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505', 'unexpected identifier error');
    }
}
$assert(DB::table('audit_logs')->where('auditable_id', $target->id)->where('event', 'admin_user_anonymized')->exists(), 'missing deletion audit');

echo "PostgreSQL deletion lifecycle: retained history, irreversible anonymization and identifier reservation passed.\n";
