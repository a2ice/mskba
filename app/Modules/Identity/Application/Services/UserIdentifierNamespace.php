<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Availability across login, public nickname and permanently reserved names.
 * Suggestions are not reservations; the database guards the final write.
 */
final class UserIdentifierNamespace
{
    /** @param list<string> $candidates
     * @return array<string, true>
     */
    public function occupied(array $candidates, ?User $owner = null): array
    {
        if ($candidates === []) {
            return [];
        }

        $reserved = DB::table('reserved_usernames')->whereIn('identifier', $candidates)->pluck('identifier');
        $rows = $this->otherIdentities($owner)->where(function ($query) use ($candidates): void {
            $query->whereIn(DB::raw('LOWER(TRIM(username))'), $candidates)
                ->orWhereIn(DB::raw('LOWER(TRIM(nickname))'), $candidates);
        })->get(['username', 'nickname']);

        return $this->collectOccupied($reserved, $rows);
    }

    /** @return array<string, true> */
    public function occupiedWithPrefix(string $prefix, User $owner): array
    {
        $pattern = $prefix.'%';
        $reserved = DB::table('reserved_usernames')->where('identifier', 'like', $pattern)->pluck('identifier');
        $rows = $this->otherIdentities($owner)->where(function ($query) use ($pattern): void {
            $query->whereRaw('LOWER(TRIM(username)) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(TRIM(nickname)) LIKE ?', [$pattern]);
        })->get(['username', 'nickname']);

        return $this->collectOccupied($reserved, $rows);
    }

    private function otherIdentities(?User $owner): Builder
    {
        // Soft-deleted users retain their identifiers. Only the same canonical
        // identity may reuse its own identifier in the other column.
        return User::withTrashed()->when($owner !== null, fn ($query) => $query->whereNotIn('id', $owner->canonical()->identityIds()));
    }

    /** @return array<string, true> */
    private function collectOccupied(iterable $reserved, iterable $rows): array
    {
        $occupied = [];
        foreach ($reserved as $identifier) {
            $occupied[$identifier] = true;
        }

        foreach ($rows as $row) {
            foreach ([$row->username, $row->nickname] as $value) {
                if (is_string($value) && trim($value) !== '') {
                    $occupied[strtolower(trim($value))] = true;
                }
            }
        }

        return $occupied;
    }
}
