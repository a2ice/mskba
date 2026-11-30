<?php

declare(strict_types=1);

/** Disposable PostgreSQL CI only. */
use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Identity\Application\UseCases\AdminForceDeleteUserHandler;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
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
