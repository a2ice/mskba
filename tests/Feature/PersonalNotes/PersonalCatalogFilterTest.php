<?php

namespace Tests\Feature\PersonalNotes;

use App\Modules\Content\Domain\Models\ContentItem;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\League\Domain\Models\League;
use App\Modules\PersonalNotes\Application\Services\PersonalNotesStore;
use App\Modules\Shop\Domain\Models\ShopCategory;
use App\Modules\Shop\Domain\Models\ShopProduct;
use App\Modules\SportsSection\Domain\Models\SportsSection;
use App\Modules\Team\Domain\Models\Team;
use App\Modules\Tournament\Domain\Models\Tournament;
use App\Modules\Venue\Domain\Models\Venue;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

final class PersonalCatalogFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['themes.active' => 'mskba_app', 'features.sports_sections.enabled' => true]);
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $this->withoutVite();
    }

    public function test_user_picker_and_catalog_search_use_private_tags_and_all_identity_fields(): void
    {
        $owner = User::factory()->create(['status' => 'confirmed']);
        $other = User::factory()->create(['status' => 'confirmed']);
        $subject = User::factory()->create([
            'status' => 'confirmed', 'username' => 'lookup_unique_login', 'nickname' => 'lookup_unique_nick',
        ]);
        $subject->createProfile(['first_name' => 'Alex', 'last_name' => 'Hooper']);
        foreach (['profile', 'discoverability', 'group_invitations'] as $type) {
            $subject->privacySettings()->updateOrCreate(['type' => $type], ['visibility' => 'everyone']);
        }
        $store = app(PersonalNotesStore::class);
        $store->replace($owner, 'user', $subject->id, ['Моя команда 100%'], null);
        $store->replace($other, 'user', $subject->id, ['Чужой тег'], null);
        $directory = app(\\App\\Modules\\Identity\\Application\\Services\\SearchDiscoverableUsers::class);
        $access = \\App\\Modules\\Identity\\Domain\\Enums\\UserPrivacySettingTypeEnum::GROUP_INVITATIONS;
        $status = \\App\\Modules\\Identity\\Domain\\Enums\\UserStatusEnum::CONFIRMED;
        foreach (['unique_login', 'unique_nick', 'Alex', 'Hooper', 'Alex Hooper', 'Hooper Alex', 'КОМАНДА 100%'] as $query) {
            $this->assertSame([$subject->id], $directory->handle($owner, $query, requiredAccess: $access, requiredStatus: $status)->pluck('id')->all());
            $this->actingAs($owner)->getJson(route('participants.index', ['fragment' => 'count', 'q' => $query]))
                ->assertOk()->assertExactJson(['total' => 1]);
        }
        $this->assertTrue($directory->handle($other, 'КОМАНДА 100%')->isEmpty());
        $this->assertTrue($directory->handle($owner, 'Чужой тег')->isEmpty());
        $this->assertTrue($directory->handle($owner, '100_')->isEmpty());
        $subject->privacySettings()->where('type', 'group_invitations')->update(['visibility' => 'nobody']);
        $this->assertTrue($directory->handle($owner, 'КОМАНДА 100%', requiredAccess: $access)->isEmpty());
        $subject->privacySettings()->where('type', 'profile')->update(['visibility' => 'nobody']);
        $this->assertTrue($directory->handle($owner, 'КОМАНДА 100%')->isEmpty());
        $this->assertTrue($directory->handle($owner, 'Alex Hooper')->isEmpty());
        $this->assertSame([$subject->id], $directory->handle($owner, 'unique_login')->pluck('id')->all());
        $subject->privacySettings()->where('type', 'discoverability')->update(['visibility' => 'nobody']);
        $this->assertTrue($directory->handle($owner, 'unique_login')->isEmpty());
    }

    public function test_private_filter_intersects_visibility_and_other_filters_before_count_and_pagination(): void
    {
        $owner = User::factory()->create(['status' => 'confirmed']);
        $other = User::factory()->create(['status' => 'confirmed']);
        $subject = User::factory()->create(['status' => 'confirmed', 'username' => 'notes-filter-user']);
        $subject->privacySettings()->updateOrCreate(['type' => 'profile'], ['visibility' => 'everyone']);
        $subject->privacySettings()->updateOrCreate(['type' => 'discoverability'], ['visibility' => 'everyone']);
        $venue = Venue::factory()->create(['status' => 'confirmed', 'is_published' => true, 'name' => 'Notes Filter Venue']);
        $secondVenue = Venue::factory()->create(['status' => 'confirmed', 'is_published' => true, 'name' => 'Other Filter Venue']);
        $event = Event::factory()->create(['status' => 'published', 'visibility' => 'public', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
        $team = Team::query()->create(['created_by_actor_id' => $event->organizer_actor_id, 'name' => 'Notes Filter Team', 'alias' => 'notes-filter-team', 'status' => 'active']);
        $league = League::query()->create(['name' => 'Notes League', 'alias' => 'notes-filter-league', 'status' => 'active', 'owner_user_id' => $owner->id]);
        $tournament = Tournament::factory()->create(['status' => 'confirmed']);
        $section = SportsSection::factory()->create(['status' => 'active']);
        $category = ShopCategory::create(['name' => 'Notes Category', 'slug' => 'notes-filter-category', 'status' => 'published']);
        $product = ShopProduct::create(['name' => 'Notes Product', 'slug' => 'notes-filter-product', 'status' => 'published']);
        $product->categories()->attach($category);
        $content = ContentItem::query()->create([
            'created_by_user_id' => $owner->id, 'updated_by_user_id' => $owner->id,
            'type' => 'material', 'title' => 'Notes Article', 'alias' => 'notes-filter-article', 'status' => 'published',
            'short_description' => 'Описание', 'full_description' => 'Текст',
            'publish_in_feed' => true, 'feed_published_at' => now()->subDay(),
        ]);

        $targets = [
            'venues' => ['venue', $venue],
            'participants.index' => ['user', $subject],
            'teams.index' => ['team', $team],
            'events.index' => ['event', $event],
            'leagues.index' => ['league', $league],
            'tournaments.index' => ['tournament', $tournament],
            'sports-sections.index' => ['sports_section', $section],
            'shop.index' => ['product', $product],
            'news.index' => ['content', $content],
        ];
        $store = app(PersonalNotesStore::class);
        foreach ($targets as [$type, $target]) {
            $store->replace($owner, $type, $target->id, ['Общий личный тег', 'Второй тег'], null);
            $store->replace($other, $type, $target->id, ['Чужой личный тег'], null);
        }
        $store->replace($owner, 'venue', $secondVenue->id, ['Общий личный тег'], 'Только мои данные');
        $ids = array_column($store->catalogTagOptions($owner), 'id');
        $foreign = $store->catalogTagOptions($other)[0]['id'];
        $this->assertCount(2, $ids);

        foreach ($targets as $route => [$type, $target]) {
            $params = ['fragment' => 'count', 'personal_tag_ids' => $ids];
            $this->getJson(route($route, $params))->assertForbidden();
        }
        $this->actingAs($owner);
        foreach ($targets as $route => [$type, $target]) {
            $params = ['fragment' => 'count', 'personal_tag_ids' => $ids];
            $this->getJson(route($route, $params))->assertOk()->assertExactJson(['total' => 1]);
            $this->getJson(route($route, ['fragment' => 'count', 'personal_tag_ids' => [$foreign]]))->assertOk()->assertExactJson(['total' => 0]);
            $searchKey = match ($route) {
                'venues' => 'search',
                'tournaments.index' => 'query',
                default => 'q',
            };
            $expected = $route === 'venues' ? 2 : 1;
            $this->getJson(route($route, ['fragment' => 'count', $searchKey => 'ЛИЧНЫЙ ТЕГ']))
                ->assertOk()->assertExactJson(['total' => $expected]);
            $this->getJson(route($route, ['fragment' => 'count', $searchKey => 'ЛИЧНЫЙ ТЕГ', 'personal_tag_ids' => $ids]))
                ->assertOk()->assertExactJson(['total' => 1]);
            $this->getJson(route($route, ['fragment' => 'count', $searchKey => 'Чужой личный']))
                ->assertOk()->assertExactJson(['total' => 0]);
            $this->get(route($route, ['personal_tag_ids' => $ids]))->assertOk()
                ->assertSee('data-note-type="'.$type.'"', false)
                ->assertSee('data-personal-tag-filter', false)
                ->assertSee('Общий личный тег')->assertDontSee('Чужой личный тег')
                ->assertDontSee('data-note-mode="section"', false);
        }
        $this->getJson(route('venues', ['fragment' => 'count', 'personal_tag_ids' => $ids, 'search' => 'Other Filter']))->assertOk()->assertExactJson(['total' => 0]);
        $response = $this->get(route('venues', ['personal_tag_ids' => $ids]))->assertOk()
            ->assertSee('Notes Filter Venue')->assertDontSee('Other Filter Venue')
            ->assertSee('Общий личный тег')->assertDontSee('Чужой личный тег')
            ->assertSee('data-personal-note-mount', false)->assertDontSee('data-note-mode="section"', false)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->getJson(route('venues', ['fragment' => 'items', 'personal_tag_ids' => $ids]))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('has_more', false);
        $this->get(route('venues.show', $venue->routeIdentifier()))->assertOk()
            ->assertSee('data-note-mode="section"', false)->assertSee('href="#personal-notes"', false);
        $this->getJson(route('personal-notes.tag-options'))->assertOk()
            ->assertJsonCount(2, 'tags')->assertJsonMissing(['name' => 'Чужой личный тег']);
        $details = $this->getJson(route('personal-notes.search', ['tag' => 'Общий личный тег']))->assertOk()->json('data');
        foreach ($details as $detail) {
            $this->followingRedirects()->get($detail['url'])->assertOk()
                ->assertSee('data-note-mode="section"', false);
        }
        $this->getJson(route('venues', ['fragment' => 'count', 'search' => 'Other Filter']))
            ->assertOk()->assertExactJson(['total' => 1]);
        $venue->update(['is_published' => false]);
        $this->getJson(route('venues', ['fragment' => 'count', 'personal_tag_ids' => $ids]))->assertOk()->assertExactJson(['total' => 0]);
        $this->getJson(route('venues', ['fragment' => 'count', 'search' => 'Личный тег', 'personal_tag_ids' => $ids]))
            ->assertOk()->assertExactJson(['total' => 0]);
        $subject->privacySettings()->where('type', 'profile')->update(['visibility' => 'nobody']);
        $this->getJson(route('participants.index', ['fragment' => 'count', 'personal_tag_ids' => $ids]))->assertOk()->assertExactJson(['total' => 0]);
        $this->getJson(route('participants.index', ['fragment' => 'count', 'q' => 'Личный тег']))
            ->assertOk()->assertExactJson(['total' => 0]);
        $this->actingAs($other)->getJson(route('venues', ['fragment' => 'count', 'personal_tag_ids' => $ids]))->assertOk()->assertExactJson(['total' => 0]);
        $this->getJson(route('venues', ['fragment' => 'count', 'search' => 'Общий личный']))
            ->assertOk()->assertExactJson(['total' => 0]);
        $this->app['auth']->guard('web')->logout();
        $this->getJson(route('venues', ['fragment' => 'count', 'search' => 'Общий личный']))
            ->assertOk()->assertExactJson(['total' => 0]);

    }
}
