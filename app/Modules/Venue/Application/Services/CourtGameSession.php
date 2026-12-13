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
        return $this->cache()->get($this->key($court));
    }

    private function mutate(VenueCourt $court, callable $change, ?array $frame = null, array $frames = []): array
    {
        $key = $this->key($court);
        $state = $this->cache()->lock($key.':lock', 10)->block(3, function () use ($key, $change) {
            $state = $change($this->cache()->get($key));
            $state['revision'] = ($state['revision'] ?? 0) + 1;
            $this->cache()->put($key, $state, now()->addMinutes(15));
            return $state;
        });
        // Only a revision signal goes on the public channel. The snapshot
        // itself is always retrieved through the court visibility policy.
        try { if ($court->venue->is_published && $court->venue->status->isPubliclyVisible()) event(new CourtGameChanged((int) $court->id, $state['id'], $state['revision'], $frame, $frames, $frame ? collect($state['players'])->firstWhere('ballId',$frame['ballId'])['membership'] : null)); }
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
                'players' => [$this->member($user, 1, $tab)], 'links' => [],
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

    public function update(VenueCourt $court, User $user, string $id, string $tab, array $ball, array $frames = []): array
    {
        return $this->mutate($court, function (?array $state) use ($user, $id, $tab, $ball, $frames) {
            $this->assertGame($state, $id);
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
                    'state' => $member['state'], 'frames' => $member['frames'] ?? [], 'online' => $member['seen'] > time()-45];
            }, $state['players']),
        ];
    }
}
