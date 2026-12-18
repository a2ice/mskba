<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use App\Modules\Venue\Infrastructure\Broadcasting\CourtGameChanged;

/** Ephemeral practice sessions. A lock serializes admission, ownership and state writes. */
final class CourtGameSession
{
    private function key(VenueCourt $court): string { return 'court-game:v1:'.$court->id; }
    private function cache() { return Cache::store('redis'); }

    public function read(VenueCourt $court): ?array
    {
        return $this->active($this->cache()->get($this->key($court)));
    }

    private function active(?array $state): ?array
    {
        if ($state && in_array($state['mode'], ['activity','hosted'], true) && ! $state['ended'] && ($state['players'][0]['seen'] ?? 0) <= time()-45) return null;
        if ($state && $state['mode'] === 'hosted') {
            $state['players'] = array_values(array_filter($state['players'], fn ($p) => $p['userId'] === $state['owner'] || $p['seen'] > time()-45));
        }
        return $state;
    }

    private function mutate(VenueCourt $court, callable $change, ?array $frame = null, array $frames = [], bool $activity = false): array
    {
        $key = $this->key($court);
        $state = $this->cache()->lock($key.':lock', 10)->block(3, function () use ($key, $change) {
            $state = $change($this->active($this->cache()->get($key)));
            $state['revision'] = ($state['revision'] ?? 0) + 1;
            $this->cache()->put($key, $state, now()->addMinutes(15));
            return $state;
        });
        // Public motion frames contain only validated scene coordinates. Admission
        // and profile projections are read through the court visibility policy.
        try { if ($court->venue->is_published && $court->venue->status->isPubliclyVisible()) event(new CourtGameChanged((int) $court->id, $state['id'], $state['revision'], $frame, $frames, $frame ? collect($state['players'])->firstWhere('ballId',$frame['ballId'])['membership'] : null, $activity ? ($state['activity'] ?? null) : null)); }
        catch (\Throwable $e) { report($e); }
        return $state;
    }

    public function start(VenueCourt $court, User $user, int $capacity, string $mode, string $tab): array
    {
        return $this->mutate($court, function (?array $old) use ($user, $capacity, $mode, $tab) {
            abort_if($old && ! $old['ended'], 409, 'На площадке уже идёт игра.');
            return [
                'id' => (string) Str::uuid(), 'capacity' => $capacity, 'mode' => $mode,
                'owner' => (int) $user->id, 'ended' => false, 'revision' => 0,
                'players' => [$this->member($user, 1, $tab)], 'links' => [], 'requests' => [], 'activity' => null,
            ];
        });
    }

    private function member(User $user, int $ball, string $tab): array
    {
        $data = app(CourtGamePlayerData::class)->forViewer($user);
        return ['userId' => (int) $user->id, 'ballId' => $ball,
            'membership' => (string) Str::uuid(), 'name' => $data['name'] ?? 'Игрок', 'avatar' => $data['avatar'] ?? null,
            'skills' => $data['skills'] ?? [], 'tab' => hash('sha256', $tab),
            'gameAlias' => !$user->isConfirmed() && $user->consents()->where('source','court_game')->exists() ? $user->nickname : null,
            'seen' => time(), 'state' => null];
    }

    private function assertGame(?array $state, string $id): void
    {
        abort_unless($state && ! $state['ended'] && $state['id'] === $id, 410, 'Игра завершена.');
    }

    public function invitation(VenueCourt $court, User $user, string $id): string
    {
        $token = bin2hex(random_bytes(24));
        $this->mutate($court, function (?array $state) use ($user, $id, $token) {
            $this->assertGame($state, $id);
            abort_unless($state['owner'] === $user->id, 403);
            $remaining = $state['capacity'] - count($state['players']);
            abort_if($remaining <= 0, 409, 'Все места заняты.');
            if ($state['mode'] === 'individual') {
                $unused = array_filter($state['links'], fn ($link) => $link['used'] === null);
                abort_if(count($unused) >= $remaining, 409, 'Все свободные места уже имеют приглашения.');
            } else {
                // A new shared link invalidates the previous one.
                $state['links'] = [];
            }
            $state['links'][hash('sha256', $token)] = ['used' => null];
            return $state;
        });
        return $token;
    }

    public function join(VenueCourt $court, User $user, string $id, ?string $token, string $tab): array
    {
        return $this->mutate($court, function (?array $state) use ($user, $id, $token, $tab) {
            $this->assertGame($state, $id);
            foreach ($state['players'] as &$member) {
                if ($member['userId'] === $user->id) {
                    $hash = hash('sha256', $tab);
                    abort_if($member['tab'] !== $hash && $member['seen'] > time()-45, 409, 'Игра уже открыта в другой вкладке.');
                    $member['tab'] = $hash; $member['seen'] = time();
                    return $state;
                }
            }
            unset($member);
            abort_if(count($state['players']) >= $state['capacity'], 409, 'Все места заняты.');
            abort_if(in_array($state['mode'], ['activity','request','hosted'], true), 403, 'Сначала отправь запрос на вход.');
            $hash = $token ? hash('sha256', $token) : null;
            if ($state['mode'] === 'individual') {
                abort_unless($hash && isset($state['links'][$hash]) && $state['links'][$hash]['used'] === null, 403, 'Нужно индивидуальное приглашение.');
                $state['links'][$hash]['used'] = (int) $user->id;
            } elseif ($hash !== null) {
                abort_unless(isset($state['links'][$hash]), 403, 'Ссылка больше не действует.');
            }
            $taken = array_column($state['players'], 'ballId');
            $ball = array_values(array_diff(range(1, $state['capacity']), $taken))[0];
            $state['players'][] = $this->member($user, $ball, $tab);
            return $state;
        });
    }

    /** Only the first player may publish their local simulation. No images or personal profile fields are sent. */
    public function activity(VenueCourt $court, User $user, string $id, string $tab, array $activity): array
    {
        return $this->mutate($court, function (?array $state) use ($user, $id, $tab, $activity) {
            $this->assertGame($state, $id);
            abort_unless(in_array($state['mode'], ['activity','hosted'], true) && $state['owner'] === $user->id && $state['players'][0]['tab'] === hash('sha256', $tab), 403);
            abort_if($state['mode'] === 'hosted' && ($activity['mode'] !== 'team' || empty($activity['match'])), 409, 'Совместный матч должен сохраняться.');
            $previous = $state['activity']['sequence'] ?? 0;
            abort_if($activity['sequence'] <= $previous, 409, 'Устаревший кадр.');
            foreach ($activity['slots'] as $slot) {
                abort_unless($slot['frame']['sequence'] === $activity['sequence'], 422);
            }
            $state['activity'] = $activity;
            $state['players'][0]['seen'] = time();
            return $state;
        }, activity: true);
    }

    public function requestJoin(VenueCourt $court, User $user, string $id, string $tab): array
    {
        return $this->mutate($court, function (?array $state) use ($user, $id, $tab) {
            $this->assertGame($state, $id);
            abort_if(collect($state['players'])->contains('userId', $user->id), 409, 'Ты уже в игре.');
            abort_if(count($state['players']) >= $state['capacity'], 409, 'Все места заняты.');
            $requests = array_filter($state['requests'] ?? [], fn ($r) => $r['expires'] > time());
            $existing = collect($requests)->firstWhere('userId', $user->id);
            if ($existing) {
                abort_unless($existing['tab'] === hash('sha256', $tab), 409, 'Запрос открыт в другой вкладке.');
                return $state;
            }
            abort_if(count($requests) >= 12, 429, 'Слишком много запросов.');
            $key = (string) Str::uuid();
            $requests[$key] = ['id'=>$key, 'userId'=>(int) $user->id, 'tab'=>hash('sha256', $tab), 'expires'=>time()+120];
            $state['requests'] = $requests;
            return $state;
        });
    }

    public function decideJoin(VenueCourt $court, User $user, string $id, string $tab, string $requestId, bool $accept): array
    {
        return $this->mutate($court, function (?array $state) use ($user, $id, $tab, $requestId, $accept) {
            $this->assertGame($state, $id);
            $owner = collect($state['players'])->firstWhere('userId', $user->id);
            abort_unless($state['owner'] === $user->id && $owner && $owner['tab'] === hash('sha256', $tab), 403);
            $pending = $state['requests'][$requestId] ?? null;
            abort_unless($pending && $pending['expires'] > time(), 410, 'Запрос уже не действует.');
            unset($state['requests'][$requestId]);
            if (! $accept) return $state;
            abort_if(count($state['players']) >= $state['capacity'], 409, 'Все места заняты.');
            $guest = User::query()->find($pending['userId']);
            abort_unless($guest && ! $guest->isBlocked() && ! $guest->trashed() && $guest->canonical()->id === $guest->id, 410, 'Игрок недоступен.');
            abort_if(collect($state['players'])->contains('userId', $guest->id), 409);
            $taken = array_column($state['players'], 'ballId');
            $teamSlots = collect($state['activity']['slots'] ?? [])
                ->filter(fn ($slot) => $slot['actor'] && empty($slot['rest']) && $slot['frame']['ballId'] > 1 && $slot['frame']['ballId'] !== 7 && $slot['frame']['ballId'] <= 17)
                ->map(fn ($slot) => $slot['frame']['ballId'])->all();
            $team = in_array($state['mode'], ['activity','hosted'], true) && ($state['activity']['mode'] ?? null) === 'team' && !empty($state['activity']['match']);
            $available = array_values(array_diff(array_intersect([2,5,3,4,6,8,9,10,11,12,13,14,15,16,17], $teamSlots), $taken));
            if ($team && !empty($state['activity']['match']['size']) && ! $state['activity']['match']['started'] && ! $state['activity']['match']['opening']) {
                abort_if(count($teamSlots) !== $state['activity']['match']['size'] * 2 - 1,409,'Сначала собери полный состав.');
            }
            if ($team && $available) {
                $ball = $available[0];
                $state['mode'] = 'hosted';
                $state['capacity'] = count($teamSlots) + 1;
            } else {
                abort_if($state['mode'] === 'hosted' || $team, 409, 'Нет свободного места в составе.');
                $ball = array_values(array_diff(range(1, $state['capacity']), $taken))[0];
            }
            // Membership is reserved atomically by the owner; the same tab
            // must subsequently join. No unapproved client can submit frames.
            $member = $this->member($guest, $ball, '');
            $member['tab'] = $pending['tab'];
            $state['players'][] = $member;
            if ($state['mode'] === 'activity') {
                $state['mode'] = 'request';
                $state['activity'] = null;
            }
            return $state;
        });
    }

    /** Guests send only input. The host is the sole source of world state. */
    public function control(VenueCourt $court, User $user, string $id, string $tab, array $input): array
    {
        $key = $this->key($court);
        [$state, $packet] = $this->cache()->lock($key.':lock', 10)->block(3, function () use ($key,$id,$user,$tab,$input) {
            $state = $this->active($this->cache()->get($key));
            $this->assertGame($state, $id);
            abort_unless($state['mode'] === 'hosted' && $state['owner'] !== $user->id, 403);
            foreach ($state['players'] as &$member) {
                if ($member['userId'] !== $user->id) continue;
                abort_unless($member['tab'] === hash('sha256',$tab),403);
                abort_if(($member['input']['sequence'] ?? 0) >= $input['sequence'],409,'Устаревшая команда.');
                $packet = [...$input, 'ballId'=>$member['ballId'], 'membership'=>$member['membership'], 'received'=>(int) floor(microtime(true)*1000)];
                $member['input'] = $packet;
                $member['seen'] = time();
                $this->cache()->put($key,$state,now()->addMinutes(15));
                return [$state,$packet];
            }
            abort(403);
        });
        // Commands contain no user ids or profile fields; observers ignore
        // them. Reconnect fallback exposes the latest command only to owner.
        if ($court->venue->is_published && $court->venue->status->isPubliclyVisible()) {
            event(new CourtGameChanged((int) $court->id,$id,$state['revision'],control:$packet));
        }
        return $state;
    }

    public function update(VenueCourt $court, User $user, string $id, string $tab, array $ball, array $frames = []): array
    {
        return $this->mutate($court, function (?array $state) use ($user, $id, $tab, $ball, $frames) {
            $this->assertGame($state, $id);
            abort_if(in_array($state['mode'], ['activity','hosted'], true), 409, 'Используй поток активности.');
            foreach ($state['players'] as &$member) {
                if ($member['userId'] !== $user->id) continue;
                abort_unless($member['tab'] === hash('sha256', $tab) && $member['ballId'] === $ball['ballId'], 403);
                $previous = $member['state'];
                abort_if($previous && $ball['sequence'] <= $previous['sequence'], 409, 'Устаревший кадр.');
                // Each batch contains every captured motion sample, not just
                // the latest location. Validate ownership and monotonic order.
                $lastSequence = $previous['sequence'] ?? 0;
                $lastTime = $previous['time'] ?? 0;
                foreach ($frames as $frame) {
                    abort_unless($frame['ballId'] === $member['ballId'], 403);
                    abort_unless($frame['sequence'] > $lastSequence && $frame['time'] > $lastTime, 409, 'Устаревший кадр.');
                    $lastSequence = $frame['sequence']; $lastTime = $frame['time'];
                }
                abort_unless($frames === [] || end($frames) === $ball, 422);
                // Keep a short replay window for polling/reconnect fallback.
                $member['frames'] = $frames === [] ? [] : array_slice(array_merge($member['frames'] ?? [], $frames), -90);
                $member['state'] = $ball; $member['seen'] = time();
                return $state;
            }
            abort(403);
        }, $ball, $frames);
    }

    public function leave(VenueCourt $court, User $user, string $id, string $tab): array
    {
        return $this->mutate($court, function (?array $state) use ($user, $id, $tab) {
            $this->assertGame($state, $id);
            $member = collect($state['players'])->firstWhere('userId', $user->id);
            abort_unless($member && $member['tab'] === hash('sha256', $tab), 403);
            $state['players'] = array_values(array_filter($state['players'], fn ($p) => $p['userId'] !== $user->id));
            if ($state['players'] === [] || $state['owner'] === $user->id) $state['ended'] = true;
            return $state;
        });
    }

    public function projection(?array $state, ?User $viewer): ?array
    {
        if (! $state || $state['ended']) return null;
        return [
            'id' => $state['id'], 'revision' => $state['revision'], 'capacity' => $state['capacity'],
            'mode' => $state['mode'], 'owner' => $viewer?->id === $state['owner'],
            'activity' => $state['activity'] ?? null,
            'controls' => $viewer?->id === $state['owner'] && $state['mode'] === 'hosted'
                ? array_values(array_filter(array_column($state['players'],'input'), fn ($input) => $input['received'] > (int) floor(microtime(true)*1000)-700)) : [],
            'requested' => $viewer && collect($state['requests'] ?? [])->contains(fn ($r) => $r['userId'] === $viewer->id && $r['expires'] > time()),
            'requests' => $viewer?->id === $state['owner'] ? array_values(array_map(function ($r) use ($viewer) {
                $subject = User::query()->find($r['userId']);
                $public = $subject ? app(\App\Modules\Identity\Application\Services\PublicUserProfileService::class)->catalogEntry($subject, $viewer) : null;
                return ['id'=>$r['id'], 'name'=>$public ? (app(CourtGamePlayerData::class)->forViewer($subject)['name'] ?? 'Игрок') : 'Игрок', 'expires'=>$r['expires']];
            }, array_filter($state['requests'] ?? [], fn ($r) => $r['expires'] > time()))) : [],
            'players' => array_map(function ($member) use ($viewer) {
                $own = $viewer?->id === $member['userId'];
                // Do not publish private profile fields without the existing visibility policy.
                $subject = $own ? $viewer : User::query()->find($member['userId']);
                $public = ! $own && $subject ? app(\App\Modules\Identity\Application\Services\PublicUserProfileService::class)->catalogEntry($subject, $viewer) : null;
                $visible = $own || $public !== null;
                return ['ballId' => $member['ballId'], 'membership' => $member['membership'], 'own' => $own,
                    'name' => $visible ? $member['name'] : ($member['gameAlias'] ?? 'Игрок '.$member['ballId']),
                    'avatar' => $own ? $member['avatar'] : ($visible ? ($public['avatar_url'] ?? null) : null),
                    'build' => $visible && $subject ? app(CourtGamePlayerData::class)->buildFor($subject, $viewer) : null,
                    'state' => $member['state'], 'frames' => $member['frames'] ?? [], 'controlSequence' => $own ? ($member['input']['sequence'] ?? 0) : null, 'online' => $member['seen'] > time()-45];
            }, $state['players']),
        ];
    }
}
