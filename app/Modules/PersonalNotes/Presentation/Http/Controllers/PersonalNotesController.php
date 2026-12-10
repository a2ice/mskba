<?php

namespace App\Modules\PersonalNotes\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\PersonalNotes\Application\Services\PersonalNotesStore;
use App\Modules\PersonalNotes\Application\Services\PersonalNoteTargetRegistry;
use App\Modules\PersonalNotes\Domain\ValueObjects\PersonalTagNameVO;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PersonalNotesController extends Controller
{
    public function __construct(
        private readonly PersonalNotesStore $notes,
        private readonly PersonalNoteTargetRegistry $targets,
        private readonly CurrentActorResolver $actors,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $input = $request->validate($this->targetRules());
        $user = $this->viewer($request);
        $target = $this->target($request, $user, $input);

        return $this->privateJson($this->notes->read($user, $target['type'], $target['id']));
    }

    public function update(Request $request): JsonResponse
    {
        $input = $request->validate([
            ...$this->targetRules(),
            'tags' => ['present', 'array', 'max:'.PersonalNotesStore::MAX_TAGS],
            'tags.*' => ['required', 'string', 'max:'.PersonalTagNameVO::MAX_LENGTH],
            'comment' => ['present', 'nullable', 'string', 'max:'.PersonalNotesStore::MAX_COMMENT_LENGTH],
        ]);
        $user = $this->viewer($request);
        $target = $this->target($request, $user, $input);

        return $this->privateJson($this->notes->replace(
            $user, $target['type'], $target['id'], $input['tags'], $input['comment'],
        ));
    }

    public function tags(Request $request): JsonResponse
    {
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return $this->privateJson(['tags' => $this->notes->suggest($this->viewer($request), $input['q'] ?? '')]);
    }

    public function tagOptions(Request $request): JsonResponse
    {
        return $this->privateJson(['tags' => $this->notes->catalogTagOptions($this->viewer($request))]);
    }

    public function statuses(Request $request): JsonResponse
    {
        $input = $request->validate([
            'targets' => ['required', 'array', 'min:1', 'max:100'],
            'targets.*' => ['required', 'array:type,id'],
            'targets.*.type' => ['required', Rule::in(array_keys(PersonalNoteTargetRegistry::TYPES))],
            'targets.*.id' => ['required', 'integer', 'min:1'],
        ]);
        $user = $this->viewer($request);
        $actor = $this->actors->resolveForRequest($request);
        $marked = [];
        foreach (collect($input['targets'])->groupBy('type') as $type => $group) {
            $ids = $group->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $candidateIds = $this->notes->markedIds($user, $type, $ids);
            // Do not disclose even a marked state when access has been lost.
            foreach ($this->targets->describeMany($user, $actor, $type, $candidateIds) as $target) {
                $marked[] = ['type' => $target['type'], 'id' => $target['id']];
            }
        }

        return $this->privateJson(['marked' => $marked]);
    }

    public function search(Request $request): JsonResponse
    {
        $input = $request->validate([
            'tag' => ['required', 'string', 'max:100'],
            'after' => ['nullable', 'integer', 'min:0'],
        ]);
        $user = $this->viewer($request);
        $actor = $this->actors->resolveForRequest($request);
        $candidates = $this->notes->candidatesForTag($user, $input['tag'], (int) ($input['after'] ?? 0), 51);
        $page = array_slice($candidates, 0, 50);
        $visible = [];
        foreach (collect($page)->groupBy('type') as $type => $group) {
            $visible[$type] = $this->targets->describeMany($user, $actor, $type, $group->pluck('id')->all());
        }
        $items = [];
        foreach ($page as $candidate) {
            $target = $visible[$candidate['type']][$candidate['id']] ?? null;
            if ($target !== null) {
                $items[] = $target;
            }
        }

        return $this->privateJson([
            'data' => $items,
            'next_after' => count($candidates) > 50 ? $page[49]['note_id'] : null,
        ]);
    }

    private function targetRules(): array
    {
        return [
            'type' => ['required', Rule::in(array_keys(PersonalNoteTargetRegistry::TYPES))],
            'id' => ['required', 'integer', 'min:1'],
        ];
    }

    private function viewer(Request $request): User
    {
        $viewer = $request->user();
        abort_unless($viewer instanceof User, 401);
        $user = $viewer->canonical();
        abort_if($viewer->isBlocked() || $user->isBlocked() || $user->trashed(), 403);

        return $user;
    }

    private function target(Request $request, User $user, array $input): array
    {
        $target = $this->targets->describe($user, $this->actors->resolveForRequest($request), $input['type'], (int) $input['id']);
        abort_if($target === null, 404);

        return $target;
    }

    private function privateJson(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }
}
