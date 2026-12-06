<?php

declare(strict_types=1);

/** Real concurrent acceptance on a disposable PostgreSQL CI service only. */
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventAttendanceInvitationService;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('app.env') !== 'testing'
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'mskba_rbac_ci'
    || config('database.connections.pgsql.host') !== '127.0.0.1') {
    throw new RuntimeException('Refusing to run outside disposable CI PostgreSQL.');
}
config()->set('features.invitations.event_attendance', true);
config()->set('features.invitations.event_trust_recording', false);
$service = app(EventAttendanceInvitationService::class);

if (($argv[1] ?? null) === 'accept') {
    // Read the same pending source before the competing writer can commit.
    $record = AccountInvitation::query()->findOrFail((int) $argv[2]);
    $recipient = User::query()->findOrFail((int) $argv[3]);
    DB::statement("SET lock_timeout = '10s'");
    echo "READY\n";
    flush();
    try {
        $result = $service->accept($record, $recipient);
        echo 'RESULT '.$result->status."\n";
    } catch (HttpException $exception) {
        echo 'RESULT denied:'.$exception->getStatusCode()."\n";
    }
    exit(0);
}

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException('PostgreSQL attendance concurrency: '.$message);
    }
};
$owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
$first = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
$second = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
$actor = app(CurrentActorResolver::class)->resolve($owner, null);
$event = Event::factory()->create([
    'organizer_actor_id' => $actor->id,
    'type' => EventTypeEnum::TRAINING,
    'status' => EventStatusEnum::COMPLETED,
    'starts_at' => now()->subHours(3),
    'ends_at' => now()->subHour(),
    'max_participants' => 1,
    'is_paid' => true,
    'total_cost_minor' => 100000,
    'participant_cost_minor' => 100000,
]);
[$offer] = $service->issue($event, $owner);

$workers = [];
DB::beginTransaction();
try {
    // Hold the real aggregate lock until both independent PHP processes have
    // loaded the same pending invitation. No worker can consume it yet.
    Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
    foreach ([$first, $second] as $recipient) {
        $worker = new Process([PHP_BINARY, __FILE__, 'accept', (string) $offer->id, (string) $recipient->id]);
        $worker->setTimeout(30);
        $workers[] = $worker;
        $worker->start();
        $output = '';
        $ready = $worker->waitUntil(static function (string $type, string $chunk) use (&$output): bool {
            if ($type === Process::OUT) {
                $output .= $chunk;
            }

            return str_contains($output, "READY\n");
        });
        $assert($ready && $worker->isRunning(), 'worker did not reach concurrent acceptance');
    }
    $assert($offer->fresh()->accepted_user_id === null, 'invitation was consumed while aggregate locked');
    DB::commit();
    $outcomes = [];
    foreach ($workers as $worker) {
        $worker->wait();
        $assert($worker->isSuccessful(), 'worker failed: '.$worker->getErrorOutput());
        $assert(preg_match('/^RESULT (.+)$/m', $worker->getOutput(), $matches) === 1, 'missing worker result: '.$worker->getOutput());
        $outcomes[] = trim($matches[1]);
    }
    sort($outcomes);
    $assert($outcomes === ['completed', 'denied:403'], 'exactly one claimant must succeed: '.json_encode($outcomes));
} finally {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    foreach ($workers as $worker) {
        if ($worker->isRunning()) {
            $worker->stop(1);
        }
    }
}

$offer->refresh();
$event->refresh();
$assert($offer->status === 'completed', 'missing completed receipt');
$assert(in_array((int) $offer->accepted_user_id, [(int) $first->id, (int) $second->id], true), 'wrong recipient');
$assert($event->participants()->where('status', 'confirmed')->whereIn('user_id', [$first->id, $second->id])->count() === 1, 'duplicate or missing attendance');
$assert($offer->events()->where('event', 'attendance_recorded')->count() === 1, 'duplicate attendance audit');
$assert($offer->events()->where('event', 'accepted')->count() === 1, 'duplicate acceptance audit');
$assert($offer->events()->where('event', 'completed')->count() === 1, 'duplicate completion audit');
$assert($event->status === EventStatusEnum::COMPLETED && $event->booking_id === null
    && (int) $event->max_participants === 1 && (int) $event->participant_cost_minor === 100000
    && (int) $event->total_cost_minor === 100000, 'historical or commercial fields changed');
$winner = User::query()->findOrFail($offer->accepted_user_id);
$service->accept($offer, $winner);
$assert($offer->events()->where('event', 'attendance_recorded')->count() === 1, 'receipt replay wrote attendance');

echo "PostgreSQL attendance concurrency: one claimant, one receipt, no duplicate participation.\n";
