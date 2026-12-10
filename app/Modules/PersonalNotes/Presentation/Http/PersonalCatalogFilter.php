<?php

namespace App\Modules\PersonalNotes\Presentation\Http;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\PersonalNotes\Application\Services\PersonalNotesStore;
use App\Presentation\Http\CatalogFilterChips;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** One authenticated catalog filter contract; never grants visibility. */
final class PersonalCatalogFilter
{
    /** @var list<int> */
    public readonly array $ids;

    private ?array $options = null;

    private bool $searchUsed = false;

    private function __construct(private readonly ?User $viewer, private readonly PersonalNotesStore $store, array $ids)
    {
        $this->ids = array_values(array_unique(array_map('intval', $ids)));
    }

    public static function fromRequest(Request $request): self
    {
        $validated = $request->validate([
            'personal_tag_ids' => ['nullable', 'array', 'max:'.PersonalNotesStore::MAX_TAGS],
            'personal_tag_ids.*' => ['required', 'integer', 'min:1'],
        ]);
        $viewer = $request->user();
        $ids = $validated['personal_tag_ids'] ?? [];
        if ($viewer instanceof User && ($viewer->isBlocked() || $viewer->canonical()->isBlocked() || $viewer->canonical()->trashed())) {
            $viewer = null;
        }
        abort_if($ids !== [] && ! ($viewer instanceof User), 403);

        return new self($viewer instanceof User ? $viewer : null, app(PersonalNotesStore::class), $ids);
    }

    public function available(): bool
    {
        return $this->viewer !== null;
    }

    public function active(): bool
    {
        return $this->ids !== [];
    }

    public function options(): array
    {
        return $this->options ??= $this->viewer === null ? [] : $this->store->catalogTagOptions($this->viewer);
    }

    public function entityIds(string $type): ?Builder
    {
        return $this->active() ? $this->store->catalogEntityIdsByTagIds($this->viewer, $type, $this->ids) : null;
    }

    public function searchEntityIds(string $type, string $search): ?Builder
    {
        if (! $this->available() || trim($search) === '') {
            return null;
        }
        $this->searchUsed = true;

        return $this->store->catalogEntityIdsBySearch($this->viewer, $type, $search);
    }

    public function apply($query, string $type, string $column): void
    {
        if ($this->active()) {
            $query->whereIn($column, $this->entityIds($type));
        }
    }

    public function chips(CatalogFilterChips $chips): void
    {
        $chips->each('personal_tag_ids', $this->ids, $this->options(), fn ($tag) => $tag['id'], fn ($tag) => $tag['name']);
        // Unknown/foreign IDs match nothing, but still provide a removal control without revealing their names.
        if (array_diff($this->ids, array_column($this->options(), 'id')) !== []) {
            $chips->group('personal_tags_unavailable', 'Мои теги: недоступный тег', ['personal_tag_ids']);
        }
    }

    public function protect(Response $response): Response
    {
        if ($this->viewer !== null) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }
        if ($this->active() || $this->searchUsed) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }

        return $response;
    }
}
