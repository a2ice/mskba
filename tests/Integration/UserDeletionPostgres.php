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
$target->delete();

config(['database.connections.deletion_peer' => config('database.connections.pgsql')]);
$peer = DB::connection('deletion_peer');
$handler = app(AdminForceDeleteUserHandler::class);
$peer->beginTransaction();
try {
    // A real independent PostgreSQL transaction represents a concurrent
    // write to a polymorphic table that does not reference users by FK.
    $peer->statement('LOCK TABLE wallets IN ROW EXCLUSIVE MODE');
    try {
        $handler->handle($admin, $target->id, $target->username, 'Secret#pass123', 'Проверка параллельного изменения.');
        throw new RuntimeException('Deletion unexpectedly succeeded with an active peer writer.');
    } catch (UserCannotBeChangedException $exception) {
        $assert($exception->getCode() === 409, 'expected explicit concurrent-write conflict');
    }
    $assert(User::withTrashed()->find($target->id)?->trashed() === true, 'target was changed after refusal');
    $assert($contact->fresh()?->verified_at !== null, 'contact ownership was changed after refusal');
    $assert(! DB::table('reserved_usernames')->where('identifier', 'ci_deletion_target')->exists(), 'identifier reservation was not rolled back');
} finally {
    $peer->rollBack();
    DB::disconnect('deletion_peer');
}

$handler->handle($admin, $target->id, $target->username, 'Secret#pass123', 'Проверка полного удаления.');
$assert(User::withTrashed()->find($target->id) === null, 'target was not physically removed');
$assert(! DB::table('contacts')->where('id', $contact->id)->exists(), 'target contact was not physically removed');
$assert(! DB::table('user_trust_connections')->whereIn('id', [$outgoing, $incoming])->exists(), 'target trust directions were not deleted');
$assert(! DB::table('user_trust_connection_events')->whereIn('connection_id', [$outgoing, $incoming])->exists(), 'target trust history was not deleted');
$assert(DB::table('user_trust_connections')->where('id', $unrelated)->exists(), 'unrelated trust was deleted');
$assert(DB::table('user_trust_connection_events')->where('id', $unrelatedEvent)->whereNull('actor_user_id')->exists(), 'unrelated trust provenance was not preserved/anonymized');
foreach (['ci_deletion_target', 'ci_deletion_nickname'] as $identifier) {
    $assert(DB::table('reserved_usernames')->where('identifier', $identifier)->exists(), 'identifier not reserved: '.$identifier);
    try {
        User::factory()->create(['username' => strtoupper($identifier)]);
        throw new RuntimeException('Reserved identifier was reassigned.');
    } catch (QueryException $exception) {
        $assert((string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505', 'unexpected identifier error');
    }
}
$assert(DB::table('audit_logs')->where('auditable_id', $target->id)->where('event', 'admin_user_force_deleted')->exists(), 'missing deletion audit');

echo "PostgreSQL deletion lifecycle: concurrent writer refusal, rollback, physical deletion and identifier reservation passed.\n";
