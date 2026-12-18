<?php

namespace App\Modules\Venue\Application\Services;

use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CourtVisits
{
    private const KEY = 'court_guest_visits';

    public function onLogin(Login $event): void
    {
        if ($event->guard === 'web' && request()->hasSession()) {
            // Do not block login if analytics storage is temporarily unavailable.
            // Retain pending visits for a retry on the next authenticated write.
            if (request()->session()->has(self::KEY)) {
                rescue(fn () => $this->transfer(request(), $event->user->canonical()->id));
            }
        }
    }

    private function transfer(Request $request, int $userId): void
    {
        $pending = $request->session()->get(self::KEY, []);
        if (!$pending) {
            return;
        }
        DB::transaction(function () use ($pending, $userId) {
            foreach ($pending as $visit) {
                if (DB::table('venue_courts')->where('id', $visit['venue_court_id'])->exists()) {
                    DB::table('court_visits')->insertOrIgnore($visit + ['user_id' => $userId]);
                }
            }
        });
        $request->session()->forget(self::KEY);
    }

    public function confirmedResponse(Request $request, string $visit, int $event, string $status): void
    {
        $user = $request->user()->canonical();
        $this->transfer($request, $user->id);
        $court = DB::table('court_visits')->where('id', $visit)->where('user_id', $user->id)
            ->whereNull('exited_at')->value('venue_court_id');
        if (!$court || !DB::table('events')->where('id', $event)
            ->where('venue_id', DB::table('venue_courts')->where('id', $court)->value('venue_id'))->exists()) {
            return;
        }
        $this->record($request, $court, [
            'visit' => $visit, 'event_id' => $event,
            'op' => match ($status) {'confirmed'=>'going','left'=>'declined','tentative'=>'thinking'},
        ]);
    }

    public function record(Request $request, int $court, array $data): string
    {
        $user = $request->user()?->canonical();
        $now = now(config('app.timezone'))->format('Y-m-d H:i:s.vP');
        if ($user) {
            $this->transfer($request, $user->id);
        }
        $session = $request->session();
        if ($data['op'] === 'enter') {
            $id = (string) Str::uuid();
            $visit = [
                'id' => $id, 'venue_court_id' => $court, 'entry_type' => $data['via'],
                'entered_at' => $now, 'actions' => '[]', 'exited_at' => null, 'exit_type' => null,
            ];
            if ($user) {
                DB::table('court_visits')->insert($visit + ['user_id' => $user->id]);
            } else {
                abort_if(count($session->get(self::KEY, [])) >= 256, 429);
                $session->put(self::KEY.'.'.$id, $visit);
            }
            return $id;
        }

        $id = $data['visit'];
        DB::transaction(function () use ($id, $court, $session, $user, $data, $now) {
            $key = self::KEY.'.'.$id;
            if ($user) {
                $query = DB::table('court_visits')->where('id', $id)->where('user_id', $user->id)
                    ->where('venue_court_id', $court);
                $visit = (array) $query->lockForUpdate()->first();
            } else {
                $visit = $session->get($key, []);
            }
            abort_unless((int) ($visit['venue_court_id'] ?? 0) === $court, 404);
            abort_if($visit['exited_at'] !== null, 409);
            if ($data['op'] === 'exit') {
                $changes = ['exit_type' => $data['via'], 'exited_at' => $now];
            } else {
                $actions = json_decode($visit['actions'], true, flags: JSON_THROW_ON_ERROR);
                abort_if(count($actions) >= 512, 429);
                $actions[] = [
                    'type' => $data['op'], 'at' => $now,
                    'event_id' => isset($data['event_id']) ? (int) $data['event_id'] : null,
                ];
                $changes = ['actions' => json_encode($actions, JSON_THROW_ON_ERROR)];
            }
            if ($user) {
                $query->update($changes);
            } else {
                $session->put($key, array_replace($visit, $changes));
            }
        });
        return $id;
    }
}
