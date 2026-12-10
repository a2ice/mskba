<?php

namespace App\Modules\PersonalNotes\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\PersonalNotes\Domain\ValueObjects\PersonalTagNameVO;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Internal owner-scoped storage. Callers must authorize the target through
 * the relevant domain access rules before returning data or performing a write.
 * Never expose candidate IDs or stored notes directly from a public controller.
 */
final class PersonalNotesStore
{
    public const MAX_TAGS = 30;

    public const MAX_COMMENT_LENGTH = 5000;

    /** @return array{tags: list<string>, comment: ?string, has_data: bool} */
    public function read(User $viewer, string $type, int $id): array
    {
        $user = $this->owner($viewer);
        $note = $this->notes($user)->where('entity_type', $type)->where('entity_id', $id)->first();

        return $this->payload($user, $note);
    }

    /**
     * Replace the tag set and comment atomically. Empty input removes the note,
     * and removes tags after their last association disappears.
     *
     * @param  list<string>  $tags
     * @return array{tags: list<string>, comment: ?string, has_data: bool}
     */
    public function replace(User $viewer, string $type, int $id, array $tags, ?string $comment): array
    {
        $user = $this->owner($viewer);
        if (count($tags) > self::MAX_TAGS) {
            throw ValidationException::withMessages(['tags' => 'Можно добавить не более 30 тегов.']);
        }
        $names = [];
        foreach ($tags as $tag) {
            if (! is_string($tag)) {
                throw ValidationException::withMessages(['tags' => 'Укажи название тега.']);
            }
            $name = PersonalTagNameVO::from($tag);
            $names[$name->normalized] ??= $name;
        }

        $comment = $comment === null ? null : trim($comment);
        $comment = $comment === '' ? null : $comment;
        if ($comment !== null && mb_strlen($comment) > self::MAX_COMMENT_LENGTH) {
            throw ValidationException::withMessages(['comment' => 'Комментарий должен быть не длиннее 5000 символов.']);
        }

        return DB::transaction(function () use ($user, $type, $id, $names, $comment): array {
            // Serialize concurrent writes from the same account, including
            // the first write when neither a tag nor a note row exists yet.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $query = $this->notes($user)->where('entity_type', $type)->where('entity_id', $id);
            $note = (clone $query)->first();

            if ($names === [] && $comment === null) {
                $query->delete();
                $this->pruneUnusedTags($user);

                return $this->payload($user, null);
            }

            $now = now();
            if ($note === null) {
                $noteId = DB::table('personal_notes')->insertGetId([
                    'user_id' => $user->id, 'entity_type' => $type, 'entity_id' => $id,
                    'comment' => $comment, 'created_at' => $now, 'updated_at' => $now,
                ]);
            } else {
                $noteId = $note->id;
                (clone $query)->update(['comment' => $comment, 'updated_at' => $now]);
            }

            $tagIds = [];
            foreach ($names as $name) {
                $tagId = $this->tags($user)->where('normalized_name', $name->normalized)->value('id');
                $tagIds[] = $tagId ?? DB::table('personal_tags')->insertGetId([
                    'user_id' => $user->id, 'name' => $name->name, 'normalized_name' => $name->normalized,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $links = DB::table('personal_note_tag')->where('user_id', $user->id)->where('personal_note_id', $noteId);
            $links->delete();
            if ($tagIds !== []) {
                DB::table('personal_note_tag')->insert(array_map(fn ($tagId) => [
                    'user_id' => $user->id, 'personal_note_id' => $noteId, 'personal_tag_id' => $tagId,
                ], $tagIds));
            }

            $this->pruneUnusedTags($user);

            return $this->payload($user, $query->first());
        });
    }

    /** @return list<string> */
    public function suggest(User $viewer, string $prefix = ''): array
    {
        $user = $this->owner($viewer);
        $prefix = PersonalTagNameVO::normalizedPrefix($prefix);
        if (mb_strlen($prefix) > PersonalTagNameVO::MAX_LENGTH) {
            return [];
        }

        // Treat SQL wildcard characters as literal tag text.
        $escaped = strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']);

        return $this->tags($user)->whereRaw("normalized_name LIKE ? ESCAPE '!'", [$escaped.'%'])
            ->orderBy('normalized_name')->limit(20)->pluck('name')->all();
    }

    /**
     * Internal batched lookup. Authorize targets before exposing results.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function markedIds(User $viewer, string $type, array $ids): array
    {
        $user = $this->owner($viewer);

        return $this->notes($user)->where('entity_type', $type)->whereIn('entity_id', $ids)
            ->pluck('entity_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Internal cursor-based search candidates; each target must be authorized
     * before its existence or personal data is returned to the viewer.
     *
     * @return list<array{note_id: int, type: string, id: int}>
     */
    public function candidatesForTag(User $viewer, string $tag, int $after = 0, int $limit = 50): array
    {
        $user = $this->owner($viewer);
        $normalized = PersonalTagNameVO::from($tag)->normalized;

        return $this->notes($user)->where('personal_notes.id', '>', $after)
            ->join('personal_note_tag as link', function ($join): void {
                $join->on('link.user_id', '=', 'personal_notes.user_id')
                    ->on('link.personal_note_id', '=', 'personal_notes.id');
            })
            ->join('personal_tags as tag', function ($join): void {
                $join->on('tag.user_id', '=', 'link.user_id')->on('tag.id', '=', 'link.personal_tag_id');
            })
            ->where('tag.normalized_name', $normalized)
            ->orderBy('personal_notes.id')->limit(max(1, min($limit, 100)))
            ->get(['personal_notes.id', 'personal_notes.entity_type', 'personal_notes.entity_id'])
            ->map(fn ($row) => [
                'note_id' => (int) $row->id, 'type' => $row->entity_type, 'id' => (int) $row->entity_id,
            ])->all();
    }

    /**
     * Owner/type scoped SQL subquery for an existing access-aware catalog.
     * Each selected tag must be present (AND); never materialize an ID list.
     * The caller must intersect this with its ordinary visibility query.
     *
     * @param  list<string>  $tags
     */
    public function catalogEntityIds(User $viewer, string $type, array $tags): Builder
    {
        $user = $this->owner($viewer);
        abort_unless(isset(PersonalNoteTargetRegistry::TYPES[$type]), 422);
        $normalized = array_values(array_unique(array_map(
            fn (string $tag): string => PersonalTagNameVO::from($tag)->normalized,
            $tags,
        )));
        abort_if($normalized === [] || count($normalized) > self::MAX_TAGS, 422);

        return $this->notes($user)->where('personal_notes.entity_type', $type)
            ->join('personal_note_tag as link', function ($join): void {
                $join->on('link.user_id', '=', 'personal_notes.user_id')
                    ->on('link.personal_note_id', '=', 'personal_notes.id');
            })
            ->join('personal_tags as tag', function ($join): void {
                $join->on('tag.user_id', '=', 'link.user_id')->on('tag.id', '=', 'link.personal_tag_id');
            })
            ->whereIn('tag.normalized_name', $normalized)
            ->groupBy('personal_notes.entity_id')
            ->havingRaw('COUNT(DISTINCT tag.id) = ?', [count($normalized)])
            ->select('personal_notes.entity_id');
    }

    /** @return list<array{id: int, name: string}> */
    public function catalogTagOptions(User $viewer): array
    {
        $owner = $this->owner($viewer);

        return $this->tags($owner)->orderBy('normalized_name')->get(['id', 'name'])
            ->map(fn ($row) => ['id' => (int) $row->id, 'name' => $row->name])->all();
    }

    /** @param list<int> $tagIds */
    public function catalogEntityIdsByTagIds(User $viewer, string $type, array $tagIds): Builder
    {
        $owner = $this->owner($viewer);
        $tagIds = array_values(array_unique(array_map('intval', $tagIds)));
        abort_unless(isset(PersonalNoteTargetRegistry::TYPES[$type]), 422);
        abort_if($tagIds === [] || count($tagIds) > self::MAX_TAGS || min($tagIds) < 1, 422);

        return $this->notes($owner)->where('personal_notes.entity_type', $type)
            ->join('personal_note_tag as link', function ($join): void {
                $join->on('link.user_id', '=', 'personal_notes.user_id')
                    ->on('link.personal_note_id', '=', 'personal_notes.id');
            })
            ->whereIn('link.personal_tag_id', $tagIds)
            ->groupBy('personal_notes.entity_id')
            ->havingRaw('COUNT(DISTINCT link.personal_tag_id) = ?', [count($tagIds)])
            ->select('personal_notes.entity_id');
    }

    /** Match a literal, Unicode-normalized substring of one of the viewer's own tags. */
    public function catalogEntityIdsBySearch(User $viewer, string $type, string $search): Builder
    {
        $owner = $this->owner($viewer);
        abort_unless(isset(PersonalNoteTargetRegistry::TYPES[$type]), 422);
        $needle = PersonalTagNameVO::normalizedPrefix($search);
        $escaped = strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']);

        return $this->notes($owner)->where('personal_notes.entity_type', $type)
            ->join('personal_note_tag as link', function ($join): void {
                $join->on('link.user_id', '=', 'personal_notes.user_id')
                    ->on('link.personal_note_id', '=', 'personal_notes.id');
            })
            ->join('personal_tags as tag', function ($join): void {
                $join->on('tag.user_id', '=', 'link.user_id')->on('tag.id', '=', 'link.personal_tag_id');
            })
            ->whereRaw("tag.normalized_name LIKE ? ESCAPE '!'", ['%'.$escaped.'%'])
            ->when($needle === '', fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->select('personal_notes.entity_id');
    }

    /** Called under the same owner lock as note replacement. */
    private function pruneUnusedTags(User $owner): void
    {
        $this->tags($owner)->whereNotExists(function (Builder $query): void {
            $query->selectRaw('1')->from('personal_note_tag as link')
                ->whereColumn('link.user_id', 'personal_tags.user_id')
                ->whereColumn('link.personal_tag_id', 'personal_tags.id');
        })->delete();
    }

    private function owner(User $viewer): User
    {
        $user = $viewer->canonical();
        abort_if($viewer->isBlocked() || $user->isBlocked() || $user->trashed(), 403);

        return $user;
    }

    private function notes(User $user): Builder
    {
        return DB::table('personal_notes')->where('personal_notes.user_id', $user->id);
    }

    private function tags(User $user): Builder
    {
        return DB::table('personal_tags')->where('personal_tags.user_id', $user->id);
    }

    /** @return array{tags: list<string>, comment: ?string, has_data: bool} */
    private function payload(User $user, ?object $note): array
    {
        if ($note === null) {
            return ['tags' => [], 'comment' => null, 'has_data' => false];
        }

        $tags = $this->tags($user)
            ->join('personal_note_tag as link', function ($join): void {
                $join->on('link.user_id', '=', 'personal_tags.user_id')->on('link.personal_tag_id', '=', 'personal_tags.id');
            })
            ->where('link.personal_note_id', $note->id)
            ->orderBy('personal_tags.normalized_name')->pluck('personal_tags.name')->all();

        return ['tags' => $tags, 'comment' => $note->comment, 'has_data' => true];
    }
}
