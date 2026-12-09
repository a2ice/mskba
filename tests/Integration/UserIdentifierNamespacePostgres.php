<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Models\User;
use Illuminate\Contracts\Console\Kernel;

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
        fwrite(STDERR, 'PostgreSQL identifier namespace: '.$message.PHP_EOL);
        exit(1);
    }
};

$connect = static function () {
    $port = (int) config('database.connections.pgsql.port');
    $connection = pg_connect("host=127.0.0.1 port={$port} dbname=mskba_rbac_ci user=rbac_ci password=ci-only-disposable", PGSQL_CONNECT_FORCE_NEW);
    if ($connection === false) {
        throw new RuntimeException('Cannot connect to disposable PostgreSQL.');
    }

    return $connection;
};

foreach (['username', 'nickname'] as $index => $firstColumn) {
    $secondColumn = $firstColumn === 'username' ? 'nickname' : 'username';
    $first = User::factory()->create(['username' => 'ci_namespace_a_'.$index]);
    $second = User::factory()->create(['username' => 'ci_namespace_b_'.$index]);
    $identifier = 'ci_namespace_claim_'.$index;
    $a = $connect();
    $b = $connect();

    try {
        pg_query($a, 'BEGIN');
        pg_query($b, 'BEGIN');
        pg_query($b, "SET LOCAL statement_timeout = '10s'");
        $assert(pg_query_params($a, 'UPDATE users SET '.$firstColumn.' = $1 WHERE id = $2', [$identifier, $first->id]) !== false, 'first write failed');

        $assert(pg_send_query_params($b, 'UPDATE users SET '.$secondColumn.' = $1 WHERE id = $2', [strtoupper($identifier), $second->id]), 'could not send concurrent query');

        // While the winner is uncommitted, the competing write must wait
        // rather than claim the same identifier in the other column.
        usleep(200000);
        $assert(pg_connection_busy($b), 'concurrent writer did not wait for the identifier lock');
        $assert(pg_query($a, 'COMMIT') !== false, 'first writer failed to commit');

        $result = pg_get_result($b);
        $assert($result !== false, 'concurrent result is missing');
        $assert(pg_result_error_field($result, PGSQL_DIAG_SQLSTATE) === '23505', 'second writer was not rejected by the unique guard');
        $assert(pg_result_error_field($result, PGSQL_DIAG_CONSTRAINT_NAME) === 'users_identifier_namespace', 'unexpected constraint rejected the writer');
        pg_get_result($b);
        pg_query($b, 'ROLLBACK');

        $assert($first->fresh()->{$firstColumn} === $identifier, 'winning assignment was lost');
        $assert(strtolower((string) $second->fresh()->{$secondColumn}) !== $identifier, 'losing assignment was persisted');
    } finally {
        pg_close($a);
        pg_close($b);
    }
}

echo "PostgreSQL identifier namespace: both cross-column races rejected.\n";
