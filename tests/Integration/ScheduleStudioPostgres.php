<?php

declare(strict_types=1);

use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum;
use App\Modules\Contract\Domain\Models\Contract;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\ManagementScheduleOccupancyCommand;
use App\Modules\Venue\Application\Services\ManagementScheduleProjection;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\Services\VenueExternalRentalRecords;
use App\Modules\VenueBooking\Application\UseCases\PublishVenueBookingPolicyHandler;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('app.env') !== 'testing' || config('database.default') !== 'pgsql'
    || ! in_array(config('database.connections.pgsql.database'), ['mskba_rbac_ci', 'mskba_1284_qa'], true)
    || config('database.connections.pgsql.host') !== '127.0.0.1') {
    throw new RuntimeException('Refusing to run outside disposable PostgreSQL.');
}
config()->set('features.venue_rental.rental_flow', true);
if (($argv[1] ?? null) === 'worker') {
    $data = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
    $venue = Venue::query()->findOrFail($data['venue']);
    $user = User::query()->findOrFail($data['user']);
    $actor = app(CurrentActorResolver::class)->resolve($user, null);
    DB::select("select set_config('application_name', ?, false)", [$data['tag']]);
    DB::statement("SET lock_timeout = '10s'");
    DB::statement("SET statement_timeout = '20s'");
    echo "READY\n";
    flush();
    try {
        if ($data['action'] === 'record') {
            app(VenueExternalRentalRecords::class)->record($venue, $data['court'], $actor, $data['input']);
        } else {
            app(ManagementScheduleOccupancyCommand::class)->apply($venue, $data['court'], $user, $actor, $data['input']);
        }
        echo "RESULT ok\n";
    } catch (HttpException $e) {
        echo 'RESULT denied:'.$e->getStatusCode()."\n";
    }
    exit(0);
}
$assert = static function (bool $ok, string $reason): void {
    if (! $ok) {
        throw new RuntimeException('Schedule Studio PostgreSQL: '.$reason);
    }
};
$owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
$venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
$court = $venue->primaryCourt()->firstOrFail();
$contract = Contract::query()->create([
    'family' => ContractFamilyEnum::MEMBERSHIP, 'name' => 'Concurrency fixture',
    'status' => ContractStatusEnum::ACTIVE, 'assigner' => UserParticipationRoleAssignerEnum::OTHER->value,
    'starts_at' => now()->subDay(),
]);
$contract->membership()->create([
    'scope_type' => ContractMembershipScopeTypeEnum::VENUE, 'scope_id' => $venue->id,
    'user_id' => $owner->id, 'access_level' => VenueMembershipAccessLevelEnum::OWNER->value,
]);
$contract->permissions()->createMany(array_map(fn ($p) => ['permission' => $p->value], VenueMembershipAccessLevelEnum::OWNER->defaultPermissions()));
app(PublishVenueBookingPolicyHandler::class)->handle($venue, $owner, [
    'is_enabled' => true, 'allows_whole' => true, 'allows_halves' => false,
    'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180,
    'time_step_minutes' => 30, 'minimum_lead_time_minutes' => 120, 'maximum_advance_days' => 90,
    'currency' => 'RUB', 'whole_price_per_step_minor' => 50000, 'half_price_per_step_minor' => null,
    'hold_duration_minutes' => 30, 'requires_payment' => true, 'payment_window_minutes' => 30,
    'quote_validity_minutes' => 15, 'cancellation_before_minutes' => 1440,
]);
$day = now(config('app.timezone'))->addWeek();
$date = $day->toDateString();
$venue->schedule()->create(['timezone' => config('app.timezone')])->intervals()->create([
    'day_of_week' => $day->dayOfWeekIso, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0,
]);
$read = fn () => app(ManagementScheduleProjection::class)->read($venue->fresh(), $court->fresh(), $date, $date, true, true);
$record = fn ($version, $start) => [
    'record_key' => (string) Str::uuid(), 'record_confirmed' => true, 'from' => $date, 'to' => $date,
    'date' => $date, 'start' => $start, 'end' => $start + 60, 'scope' => 'whole',
    'version' => $version, 'renter_kind' => 'unknown',
];
$race = function (array $commands) use ($venue, $court, $owner, $assert): array {
    $processes = [];
    $tags = [];
    DB::beginTransaction();
    try {
        Venue::query()->whereKey($venue->id)->lockForUpdate()->firstOrFail();
        foreach ($commands as [$action, $input]) {
            $tag = 'studio-'.Str::uuid();
            $tags[] = $tag;
            $process = new Process([PHP_BINARY, __FILE__, 'worker', json_encode([
                'venue' => $venue->id, 'court' => $court->id, 'user' => $owner->id,
                'tag' => $tag, 'action' => $action, 'input' => $input,
            ], JSON_THROW_ON_ERROR)]);
            $process->setTimeout(30);
            $process->start();
            $processes[] = $process;
            $assert($process->waitUntil(fn ($type, $buffer) => str_contains($buffer, 'READY')), 'worker not ready');
        }
        $deadline = microtime(true) + 7;
        do {
            DB::select('select pg_stat_clear_snapshot()');
            $waiting = (int) DB::table('pg_stat_activity')->whereIn('application_name', $tags)->where('wait_event_type', 'Lock')->count();
            if ($waiting === count($tags)) {
                break;
            }
            usleep(30000);
        } while (microtime(true) < $deadline);
        $assert($waiting === count($tags), 'workers did not simultaneously wait on locks');
        // A court-first worker would already own this row and NOWAIT would fail.
        VenueCourt::query()->whereKey($court->id)->lock('FOR UPDATE NOWAIT')->firstOrFail();
        DB::commit();
        $outcomes = [];
        foreach ($processes as $process) {
            $process->wait();
            $assert($process->isSuccessful(), $process->getErrorOutput().' '.$process->getOutput());
            $assert(preg_match('/RESULT (ok|denied:409)/', $process->getOutput(), $match) === 1, $process->getOutput());
            $outcomes[] = $match[1];
        }
        $sorted = $outcomes;
        sort($sorted);
        $assert($sorted === ['denied:409', 'ok'], 'expected one commit and one version conflict');
        return $outcomes;
    } finally {
        if (DB::transactionLevel() > 0) DB::rollBack();
        foreach ($processes as $process) if ($process->isRunning()) $process->stop();
    }
};
$version = $read()['version'];
$race([['record', $record($version, 600)], ['record', $record($version, 600)]]);
$bookings = fn () => DB::table('venue_bookings')->where('venue_id', $venue->id)->where('flow', 'external')->count();
$assert($bookings() === 1, 'overlapping records were duplicated');
$version = $read()['version'];
$outcomes = $race([
    ['occupancy', ['from' => $date, 'to' => $date, 'version' => $version, 'operation' => 'available', 'slots' => [['date' => $date, 'start' => 720], ['date' => $date, 'start' => 750]]]],
    ['record', $record($version, 720)],
]);
$assert($bookings() === ($outcomes[1] === 'ok' ? 2 : 1), 'losing operation mutated bookings');
$cell = collect($read()['days'][0]['slots'])->firstWhere('start', 720);
$assert($cell['status'] === ($outcomes[1] === 'ok' ? 'booked' : 'available'), 'incorrect effective occupancy');
$assert(DB::table('venue_booking_quotes')->where('venue_id', $venue->id)->count() === 0, 'external record created a quote');
echo "Schedule Studio PostgreSQL concurrency: venue-first locks, one winner, stale writer rejected.\n";
