<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

/** Recreational virtual skill, deliberately separate from real match assessments. */
final class CourtGameShotProgress
{
    private const COLUMNS = ['three' => 'three', 'mid' => 'mid', 'freeThrow' => 'free_throw'];

    public function skills(User $user, array $initial): array
    {
        $row = DB::table('virtual_court_shot_progress')->where('user_id', $user->id)->first();
        foreach (self::COLUMNS as $key => $column) {
            $initial[$key] = $row ? $row->{$column} / 1000 : ($initial[$key] ?? 5.0);
        }

        return $initial;
    }

    public function record(User $user, array $attempts): array
    {
        return DB::transaction(function () use ($user, $attempts): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $initial = app(CourtGamePlayerData::class)->forViewer($user)['skills'];
            $values = [];
            foreach (self::COLUMNS as $key => $column) {
                $values[$column] = (int) round($initial[$key] * 1000);
            }
            foreach ($attempts as $attempt) {
                $inserted = DB::table('virtual_court_shot_attempts')->insertOrIgnore([
                    'user_id' => $user->id, 'attempt_id' => $attempt['id'],
                ]);
                if (!$inserted) continue;
                // Older clients can still submit a queued attempt from the stripe.
                $column = self::COLUMNS[$attempt['kind'] === 'freeThrow' ? 'mid' : $attempt['kind']];
                // At normal difficulty: +0.100 for a make and -0.010 for a miss.
                // Harder shots gain more and lose less, using the existing shot cap.
                $cap = (int) $attempt['cap'];
                $delta = $attempt['made'] ? (int) round(100 * 950 / $cap) : -(int) round(10 * $cap / 950);
                $values[$column] = max(0, min(10000, $values[$column] + $delta));
            }
            $now = now();
            DB::table('virtual_court_shot_progress')->upsert(
                [['user_id' => $user->id, ...$values, 'created_at' => $now, 'updated_at' => $now]],
                ['user_id'], [...array_values(self::COLUMNS), 'updated_at'],
            );
            return $this->skills($user, $initial);
        }, 3);
    }
}
