<?php

namespace Tests\Feature\PersonalNotes;

use App\Modules\Content\Domain\Models\ContentItem;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\Game;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\League\Domain\Models\League;
use App\Modules\League\Domain\Models\LeagueSeason;
use App\Modules\Shop\Domain\Models\ShopCategory;
use App\Modules\Shop\Domain\Models\ShopProduct;
use App\Modules\SportsSection\Domain\Models\SportsSection;
use App\Modules\Team\Domain\Models\Team;
use App\Modules\Tournament\Domain\Models\Tournament;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PersonalNoteTargetAccessTest extends TestCase
{
    use RefreshDatabase;

    private function save(string $type, int $id)
    {
        return $this->putJson(route('personal-notes.update'), [
            'type' => $type, 'id' => $id, 'tags' => ['Приватная метка'], 'comment' => 'Приватная заметка',
        ]);
    }

    private function assertHidden(string $type, int $id): void
    {
        $this->getJson(route('personal-notes.show', compact('type', 'id')))->assertNotFound();
        $this->save($type, $id)->assertNotFound();
        $this->getJson(route('personal-notes.search', ['tag' => 'Приватная метка']))
            ->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(route('personal-notes.statuses'), ['targets' => [compact('type', 'id')]])
            ->assertOk()->assertExactJson(['marked' => []]);
    }

    public function test_profile_privacy_is_rechecked_after_marking(): void
    {
        $viewer = User::factory()->create();
        $subject = User::factory()->create(['status' => 'confirmed', 'username' => 'notes-subject']);
        $subject->privacySettings()->updateOrCreate(['type' => 'profile'], ['visibility' => 'selected_users'])
            ->allowedUsers()->attach($viewer);
        $this->actingAs($viewer);
        $this->save('user', $subject->id)->assertOk();
        $this->getJson(route('personal-notes.search', ['tag' => 'Приватная метка']))
            ->assertOk()->assertJsonPath('data.0.url', route('users.show', $subject->username));
        $subject->privacySettings()->where('type', 'profile')->update(['visibility' => 'nobody']);
        $this->assertHidden('user', $subject->id);
        $this->assertDatabaseCount('personal_notes', 1);
    }

    public function test_court_publication_and_deleted_parent_are_rechecked(): void
    {
        $this->actingAs(User::factory()->create());
        $venue = Venue::factory()->create(['status' => 'confirmed', 'is_published' => true]);
        $court = VenueCourt::query()->create([
            'venue_id' => $venue->id, 'name' => 'Тестовый зал', 'alias' => 'notes-court',
            'is_primary' => false, 'is_published' => true,
        ]);
        $this->save('court', $court->id)->assertOk();
        $this->getJson(route('personal-notes.search', ['tag' => 'Приватная метка']))
            ->assertOk()->assertJsonPath('data.0.url', route('venues.courts.show', [$venue->routeIdentifier(), $court->routeIdentifier()]));
        $court->update(['is_published' => false]);
        $this->assertHidden('court', $court->id);
        $court->update(['is_published' => true]);
        $this->getJson(route('personal-notes.show', ['type' => 'court', 'id' => $court->id]))->assertOk()->assertJsonPath('has_data', true);
        $venue->delete();
        $this->assertHidden('court', $court->id);
    }

    public function test_season_does_not_leak_when_parent_league_becomes_draft(): void
    {
        $this->actingAs(User::factory()->create());
        $league = League::query()->create([
            'name' => 'Тестовая лига', 'alias' => 'notes-league', 'status' => 'active',
            'owner_user_id' => User::factory()->create()->id,
        ]);
        $season = LeagueSeason::query()->create(['league_id' => $league->id, 'name' => 'Сезон', 'status' => 'active']);
        $this->save('season', $season->id)->assertOk();
        $this->getJson(route('personal-notes.search', ['tag' => 'Приватная метка']))
            ->assertOk()->assertJsonPath('data.0.url', route('leagues.seasons.show', [$league->alias, $season->id]));
        $league->update(['status' => 'draft']);
        $this->assertHidden('season', $season->id);
        $this->save('league', $league->id)->assertNotFound();
        $league->update(['status' => 'archived']);
        $this->save('league', $league->id)->assertOk();
        $this->getJson(route('personal-notes.search', ['tag' => 'Приватная метка']))
            ->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_shop_product_with_hidden_ancestor_is_no_longer_accessible(): void
    {
        $this->actingAs(User::factory()->create());
        $parent = ShopCategory::create(['name' => 'Одежда', 'slug' => 'notes-parent', 'status' => 'published']);
        $child = ShopCategory::create(['name' => 'Форма', 'slug' => 'notes-child', 'status' => 'published', 'parent_id' => $parent->id]);
        $product = ShopProduct::create(['name' => 'Форма', 'slug' => 'notes-product', 'status' => 'published']);
        $product->categories()->attach($child);
        $this->save('product', $product->id)->assertOk();
        $parent->update(['status' => 'hidden']);
        $this->assertHidden('product', $product->id);
    }

    public function test_unpublished_feed_material_is_hidden_but_published_faq_is_allowed(): void
    {
        $viewer = User::factory()->create();
        $this->actingAs($viewer);
        $material = ContentItem::query()->create([
            'created_by_user_id' => $viewer->id, 'updated_by_user_id' => $viewer->id,
            'type' => 'material', 'title' => 'Материал', 'alias' => 'notes-material', 'status' => 'published',
            'short_description' => 'Описание', 'full_description' => 'Текст материала',
            'publish_in_feed' => true, 'feed_published_at' => now()->subDay(),
        ]);
        $this->save('content', $material->id)->assertOk();
        $material->update(['feed_published_at' => now()->addDay()]);
        $this->assertHidden('content', $material->id);
        $faq = ContentItem::query()->create([
            'created_by_user_id' => $viewer->id, 'updated_by_user_id' => $viewer->id,
            'type' => 'faq', 'title' => 'Вопрос', 'alias' => 'notes-faq', 'status' => 'published',
            'short_description' => 'Описание', 'full_description' => 'Ответ',
            'publish_in_feed' => false,
        ]);
        $this->save('content', $faq->id)->assertOk();
        $this->getJson(route('personal-notes.search', ['tag' => 'Приватная метка']))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.url', route('faq.show', $faq->alias));
    }

    public function test_unconfirmed_tournament_is_hidden_from_unrelated_viewer(): void
    {
        $this->actingAs(User::factory()->create());
        $tournament = Tournament::factory()->create();
        $this->save('tournament', $tournament->id)->assertOk();
        $tournament->forceFill(['status' => 'unconfirmed'])->save();
        $this->assertHidden('tournament', $tournament->id);
    }

    public function test_game_inherits_parent_event_access_and_requires_sport_configuration(): void
    {
        $this->actingAs(User::factory()->create());
        $event = Event::factory()->create(['type' => 'game', 'visibility' => 'public']);
        $game = Game::query()->create([
            'event_id' => $event->id, 'created_by_actor_id' => $event->organizer_actor_id,
            'title' => 'Матч', 'status' => 'scheduled', 'uses_event_planning' => true,
            'timing_mode' => 'whole_game', 'scoring_type' => 'streetball', 'side_a_size' => 3, 'side_b_size' => 3,
        ]);
        $this->save('game', $game->id)->assertOk();
        $this->getJson(route('personal-notes.search', ['tag' => 'Приватная метка']))
            ->assertOk()->assertJsonPath('data.0.url', route('events.games.show', [$event->routeIdentifier(), $game->id]));
        $event->update(['visibility' => 'private']);
        $this->assertHidden('game', $game->id);
        $event->update(['visibility' => 'public']);
        $game->delete();
        $this->assertHidden('game', $game->id);
    }

    public function test_team_soft_deletion_and_conservative_draft_visibility(): void
    {
        $this->actingAs(User::factory()->create());
        $event = Event::factory()->create();
        $team = Team::query()->create([
            'created_by_actor_id' => $event->organizer_actor_id,
            'name' => 'Команда', 'alias' => 'notes-team', 'status' => 'active',
        ]);
        $this->save('team', $team->id)->assertOk();
        $team->update(['status' => 'draft']);
        $this->assertHidden('team', $team->id);
        $team->update(['status' => 'archived']);
        $this->getJson(route('personal-notes.show', ['type' => 'team', 'id' => $team->id]))->assertOk()->assertJsonPath('has_data', true);
        $team->delete();
        $this->assertHidden('team', $team->id);
    }

    public function test_sports_section_respects_publication_and_feature_flag(): void
    {
        config(['features.sports_sections.enabled' => true]);
        $this->actingAs(User::factory()->create());
        $section = SportsSection::factory()->create(['status' => 'active']);
        $this->save('sports_section', $section->id)->assertOk();
        $section->update(['status' => 'paused']);
        $this->assertHidden('sports_section', $section->id);
        $section->update(['status' => 'active']);
        config(['features.sports_sections.enabled' => false]);
        $this->assertHidden('sports_section', $section->id);
    }

    public function test_rental_requests_and_bookings_are_owner_scoped_and_respect_feature_flag(): void
    {
        config(['features.venue_rental.rental_flow' => true, 'features.venue_rental.portal' => true]);
        $owner = User::factory()->create(['status' => 'confirmed']);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $venue = Venue::factory()->create(['status' => 'confirmed']);
        $court = $venue->primaryCourt()->firstOrFail();
        $pre = VenueRentalPreRequest::query()->create([
            'public_id' => (string) Str::uuid(), 'venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'requester_user_id' => $owner->id, 'created_by_actor_id' => $actor->id,
            'idempotency_key' => (string) Str::uuid(), 'payload_hash' => str_repeat('a', 64),
            'scope' => 'whole', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
            'note' => 'Private inquiry', 'status' => 'active',
        ]);
        $booking = VenueBooking::query()->create([
            'public_id' => (string) Str::uuid(), 'flow' => 'rental', 'venue_id' => $venue->id,
            'venue_court_id' => $court->id, 'created_by_actor_id' => $actor->id, 'requester_user_id' => $owner->id,
            'quote_snapshot' => ['policy' => ['version' => 1]],
            'status' => 'held', 'scope' => 'whole', 'payment_state' => 'not_started', 'optimistic_version' => 1,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
            'held_at' => now(), 'hold_expires_at' => now()->addHour(), 'effective_protection_until' => now()->addHour(),
        ]);
        $this->actingAs($owner);
        $this->save('venue_booking', $booking->id)->assertOk();
        $this->save('venue_pre_request', $pre->id)->assertOk();
        $this->getJson(route('personal-notes.search', ['tag' => 'Приватная метка']))
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.url', route('account.venue-bookings.show', $booking))
            ->assertJsonPath('data.1.url', route('account.venue-pre-requests.show', $pre));
        $tagId = app(\App\Modules\PersonalNotes\Application\Services\PersonalNotesStore::class)->catalogTagOptions($owner)[0]['id'];
        $this->getJson(route('account.venue-bookings.index', ['personal_tag_ids' => [$tagId]]))
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.booking_id', $booking->public_id);
        $this->getJson(route('account.venue-bookings.index', ['personal_tag_ids' => [999999]]))
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs(User::factory()->create(['status' => 'confirmed']));
        $this->assertHidden('venue_booking', $booking->id);
        $this->assertHidden('venue_pre_request', $pre->id);
        $this->actingAs($owner);
        config(['features.venue_rental.rental_flow' => false]);
        $this->assertHidden('venue_booking', $booking->id);
        $this->assertHidden('venue_pre_request', $pre->id);
        $this->assertDatabaseCount('personal_notes', 2);
    }
}
