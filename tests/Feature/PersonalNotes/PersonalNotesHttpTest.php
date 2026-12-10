<?php

namespace Tests\Feature\PersonalNotes;

use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PersonalNotesHttpTest extends TestCase
{
    use RefreshDatabase;

    private function venue(): Venue
    {
        return Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED, 'is_published' => true]);
    }

    private function save(string $type, int $id, array $tags = ['Мой тег'], ?string $comment = 'Моя заметка')
    {
        return $this->putJson(route('personal-notes.update'), compact('type', 'id', 'tags', 'comment'));
    }

    private function read(string $type, int $id)
    {
        return $this->getJson(route('personal-notes.show', compact('type', 'id')));
    }

    public function test_guest_and_unknown_targets_are_rejected(): void
    {
        $venue = $this->venue();
        $this->read('venue', $venue->id)->assertUnauthorized();
        $this->save('venue', $venue->id)->assertUnauthorized();
        $this->getJson(route('personal-notes.tags'))->assertUnauthorized();
        $this->getJson(route('personal-notes.search', ['tag' => 'Мой тег']))->assertUnauthorized();
        $this->postJson(route('personal-notes.statuses'), ['targets' => [['type' => 'venue', 'id' => $venue->id]]])->assertUnauthorized();

        $this->actingAs(User::factory()->create());
        $this->save(Venue::class, $venue->id)->assertUnprocessable();
        $this->save('venue', PHP_INT_MAX)->assertNotFound();
        $this->assertDatabaseCount('personal_notes', 0);
    }

    public function test_owner_scoped_reads_batch_state_and_search_across_types(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $venue = $this->venue();
        $event = Event::factory()->create();
        $this->actingAs($alice);
        $this->save('venue', $venue->id)->assertOk()->assertJsonPath('comment', 'Моя заметка');
        $this->save('event', $event->id, ['мой тег'], null)->assertOk();
        $this->read('venue', $venue->id)->assertOk()->assertJsonPath('tags.0', 'Мой тег');
        $response = $this->getJson(route('personal-notes.search', ['tag' => 'МОЙ ТЕГ']))
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', 'venue')->assertJsonPath('data.1.type', 'event');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $targets = [['type' => 'venue', 'id' => $venue->id], ['type' => 'event', 'id' => $event->id]];
        $this->postJson(route('personal-notes.statuses'), compact('targets'))->assertOk()->assertJsonCount(2, 'marked');

        $this->actingAs($bob);
        $this->read('venue', $venue->id)->assertOk()->assertJsonPath('has_data', false);
        $this->getJson(route('personal-notes.tags'))->assertOk()->assertExactJson(['tags' => []]);
        $this->getJson(route('personal-notes.search', ['tag' => 'Мой тег']))->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(route('personal-notes.statuses'), compact('targets'))->assertOk()->assertExactJson(['marked' => []]);
        $this->save('venue', $venue->id, ['Метка Боба'], 'Заметка Боба')->assertOk();
        $this->actingAs($alice)->read('venue', $venue->id)->assertOk()->assertJsonPath('comment', 'Моя заметка');
    }

    public function test_revoked_access_hides_note_and_prevents_writes_and_search(): void
    {
        $venue = $this->venue();
        $this->actingAs(User::factory()->create());
        $this->save('venue', $venue->id)->assertOk();
        $venue->forceFill(['is_published' => false])->save();
        $this->read('venue', $venue->id)->assertNotFound();
        $this->save('venue', $venue->id, [], null)->assertNotFound();
        $this->getJson(route('personal-notes.search', ['tag' => 'Мой тег']))->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(route('personal-notes.statuses'), ['targets' => [['type' => 'venue', 'id' => $venue->id]]])
            ->assertOk()->assertExactJson(['marked' => []]);
        $this->assertDatabaseCount('personal_notes', 1);
        $venue->forceFill(['is_published' => true])->save();
        $this->read('venue', $venue->id)->assertOk()->assertJsonPath('has_data', true);
    }

    public function test_private_event_is_available_only_to_authorized_viewer(): void
    {
        $organizer = User::factory()->create();
        $actor = app(CurrentActorResolver::class)->resolve($organizer, null);
        $event = Event::factory()->create([
            'organizer_actor_id' => $actor->id, 'visibility' => EventVisibilityEnum::PRIVATE,
        ]);
        $this->actingAs($organizer)->save('event', $event->id)->assertOk();
        $this->getJson(route('personal-notes.search', ['tag' => 'Мой тег']))->assertOk()->assertJsonCount(1, 'data');

        $this->actingAs(User::factory()->create());
        $this->read('event', $event->id)->assertNotFound();
        $this->save('event', $event->id)->assertNotFound();
        $this->assertDatabaseCount('personal_notes', 1);
    }
}
