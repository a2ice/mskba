<?php

namespace Tests\Feature\Venue;

use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Location\Application\DTO\CreateLocationDTO;
use App\Modules\Location\Domain\Models\Address;
use App\Modules\Location\Domain\Models\Location;
use App\Modules\Venue\Application\UseCases\CreateAccountVenueHandler;
use App\Modules\Venue\Domain\Enums\VenueOwnershipClaimStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueOwnershipClaim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class PublicVenueCreateEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_page_primary_venues_action_links_to_public_catalog(): void
    {
        $this
            ->get(route('welcome'))
            ->assertOk()
            ->assertSee('Площадки')
            ->assertSee('href="'.route('venues').'"', false)
            ->assertDontSee('data-modal-target="create-game"', false);
    }

    public function test_guest_sees_creation_link_and_default_category_controls_on_public_venues_page(): void
    {
        $this
            ->get(route('venues'))
            ->assertOk()
            ->assertSee('data-mobile-primary-bar', false)
            ->assertSee('data-default-category', false)
            ->assertSee('data-default-category-view="cards"', false)
            ->assertSee('data-default-category-view-menu-toggle', false)
            ->assertSee('data-default-category-view-option="cards"', false)
            ->assertSee('data-default-category-view-option="list"', false)
            ->assertSee('data-default-category-view-option="map"', false)
            ->assertSee('data-modal-target="venue-catalog-filters"', false)
            ->assertSee('Карточками')
            ->assertSee('Списком')
            ->assertSee('Новая игра')
            ->assertSee('Добавить')
            ->assertSee('data-modal-target="auth-entry-classic"', false)
            ->assertDontSee('data-auth-redirect-url="'.route('venues.create', [], false).'"', false)
            ->assertSee(route('venues.create', [], false));
    }

    public function test_public_venues_catalog_filters_visible_venues_and_exposes_map_points(): void
    {
        $address = Address::factory()->create([
            'city' => 'Москва',
            'street' => 'Тестовая улица',
            'building' => '1',
            'latitude' => 55.751244,
            'longitude' => 37.618423,
            'full_address' => 'Москва, Тестовая улица, 1',
        ]);
        $location = Location::factory()->create(['address_id' => $address->id]);
        Venue::factory()->create([
            'name' => 'Бесплатная улица',
            'location_id' => $location->id,
            'raw_address' => 'Москва, Тестовая улица, 1',
            'type' => VenueTypeEnum::STREET_COURT,
            'status' => VenueStatusEnum::CONFIRMED,
            'requires_payment' => false,
            'requires_booking_approval' => false,
        ]);
        Venue::factory()->create([
            'name' => 'Платный зал',
            'type' => VenueTypeEnum::SPORTS_HALL,
            'status' => VenueStatusEnum::CONFIRMED,
            'requires_payment' => true,
        ]);

        $this->get(route('venues', [
            'type' => VenueTypeEnum::STREET_COURT->value,
            'access' => 'free',
            'view' => 'map',
        ]))
            ->assertOk()
            ->assertSee('Бесплатная улица')
            ->assertSee('default-category-toolbar', false)
            ->assertSee('name="search"', false)
            ->assertSee('form="venue-catalog-filter-form"', false)
            ->assertSee('Карточками')
            ->assertSee('Списком')
            ->assertSee('Москва, Тестовая улица, 1')
            ->assertDontSee('Россия, Москва')
            ->assertDontSee('Платный зал')
            ->assertSee('catalog-card venue-catalog-item venue-catalog-item--card', false)
            ->assertSee('catalog-card__title', false)
            ->assertSee('data-default-category-results="map"', false)
            ->assertSee('data-venue-catalog-map', false)
            ->assertSee('55.751244', false)
            ->assertSee('37.618423', false);

        $this->get(route('venues', ['view' => 'list']))
            ->assertOk()
            ->assertSee('data-default-category-view="list"', false)
            ->assertSee('venue-catalog-item--list', false);

        $this->get(route('venues', ['search' => 'несуществующая площадка']))
            ->assertOk()
            ->assertSee('Попробуйте изменить условия поиска')
            ->assertSee('Сбросить параметры');
    }

    public function test_catalog_does_not_present_unknown_payment_conditions_as_free(): void
    {
        Venue::factory()->create([
            'name' => 'Зал с неуточнёнными условиями',
            'type' => VenueTypeEnum::SPORTS_HALL,
            'status' => VenueStatusEnum::CONFIRMED,
            'requires_payment' => null,
            'requires_booking_approval' => false,
        ]);

        $this->get(route('venues'))
            ->assertOk()
            ->assertSee('Зал с неуточнёнными условиями')
            ->assertSee('Условия уточняются');

        $this->get(route('venues', ['access' => 'free']))
            ->assertOk()
            ->assertDontSee('Зал с неуточнёнными условиями');
    }

    public function test_unconfirmed_user_sees_create_link_on_public_venues_page(): void
    {
        $user = User::factory()->create([
            'status' => UserStatusEnum::UNCONFIRMED,
        ]);

        $this
            ->actingAs($user)
            ->get(route('venues'))
            ->assertOk()
            ->assertSee('Добавить')
            ->assertSee(route('venues.create', [], false));
    }

    public function test_confirmed_user_sees_create_link_on_public_venues_page(): void
    {
        $user = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
        ]);

        $this
            ->actingAs($user)
            ->get(route('venues'))
            ->assertOk()
            ->assertSee('Добавить')
            ->assertSee(route('venues.create', [], false));
    }

    public function test_create_page_requires_account_and_shows_form_for_authenticated_users(): void
    {
        $confirmedUser = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $unconfirmedUser = User::factory()->create([
            'status' => UserStatusEnum::UNCONFIRMED,
        ]);

        $this
            ->get(route('venues.create'))
            ->assertOk()->assertSee('name="login"', false)->assertDontSee('data-address-clear', false);

        $this
            ->actingAs($unconfirmedUser)
            ->get(route('venues.create'))
            ->assertOk()
            ->assertSee('Добавить площадку')
            ->assertSee('data-address-clear', false)
            ->assertSee('Я на площадке')
            ->assertDontSee('Краткое описание')
            ->assertDontSee('Полное описание')
            ->assertDontSee('Теги')
            ->assertSee('Ближайшее метро')
            ->assertSee('Подставится после выбора адреса')
            ->assertSeeInOrder(['data-address-suggest-list', 'data-address-current-location'], false)
            ->assertSee('data-address-proximity-warning', false)
            ->assertSee(route('venues.proximity-check'), false)
            ->assertSee(route('integrations.address-reverse'), false)
            ->assertSee(route('venues.store', [], false));

        $this
            ->actingAs($confirmedUser)
            ->get(route('venues.create'))
            ->assertOk()
            ->assertSee('Добавить площадку')
            ->assertSee(route('venues.store', [], false));
    }

    public function test_venue_creator_shows_only_eligible_promotion_description_in_hero(): void
    {
        // The default test theme is mskba_dark; this regression covers mskba_app.
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        \Illuminate\Support\Facades\View::getFinder()->flush();

        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);

        $this->actingAs($user)
            ->get(route('venues.create'))
            ->assertOk()
            ->assertSeeInOrder(['id="venue-create-heading"', 'data-venue-hero-promotion', 'data-wizard-step="0"', 'data-wizard-step="1"', 'data-wizard-step="2"'], false)
            ->assertSee('Регистрация')
            ->assertDontSee('Добавь площадку — получи бонусы')
            ->assertDontSee('Поля со звёздочкой обязательны.')
            ->assertDontSee('class="app-venue-create__promotion"', false)
            ->assertSee('после её первой успешной модерации')
            ->assertSee('Общие удобства площадки')
            ->assertSee('data-address-metro-badges', false)
            ->assertSee('data-validation-label="Адрес площадки"', false)
            ->assertSee('class="select-control"', false)
            ->assertSee('name="initial_courts[0][environment]"', false);

        \App\Modules\Promotions\Domain\Models\Promotion::query()
            ->where('code', 'reward_venue_first_approval')
            ->firstOrFail()
            ->update(['is_enabled' => false]);

        $this->actingAs($user)
            ->get(route('venues.create'))
            ->assertOk()
            ->assertDontSee('Добавь площадку — получи бонусы')
            ->assertDontSee('data-venue-hero-promotion', false)
            ->assertDontSee('после её первой успешной модерации');
    }

    public function test_proximity_check_warns_only_for_confirmed_venue_of_same_type_within_strong_radius(): void
    {
        $address = Address::factory()->create([
            'latitude' => 55.751244,
            'longitude' => 37.618423,
        ]);
        $location = Location::factory()->create(['address_id' => $address->id]);

        Venue::factory()->create([
            'location_id' => $location->id,
            'type' => VenueTypeEnum::STREET_COURT,
            'status' => VenueStatusEnum::CONFIRMED,
        ]);

        $this->getJson(route('venues.proximity-check', [
            'type' => VenueTypeEnum::STREET_COURT->value,
            'latitude' => 55.7513,
            'longitude' => 37.6184,
        ]))
            ->assertOk()
            ->assertJsonPath('has_conflict', true)
            ->assertJsonPath('radius_meters', 50)
            ->assertJsonPath('message', 'Рядом уже есть такая площадка.');

        $this->getJson(route('venues.proximity-check', [
            'type' => VenueTypeEnum::SPORTS_HALL->value,
            'latitude' => 55.7513,
            'longitude' => 37.6184,
        ]))
            ->assertOk()
            ->assertJsonPath('has_conflict', false)
            ->assertJsonPath('message', null);

        $this->getJson(route('venues.proximity-check', [
            'type' => VenueTypeEnum::STREET_COURT->value,
            'latitude' => 55.7530,
            'longitude' => 37.6184,
        ]))
            ->assertOk()
            ->assertJsonPath('has_conflict', false);
    }

    public function test_confirmed_user_can_submit_venue_from_public_create_page(): void
    {
        $user = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
        ]);

        $response = $this
            ->actingAs($user)
            ->post(route('venues.store'), [
                'name' => 'Публичная площадка',
                'type' => VenueTypeEnum::STREET_COURT->value,
                'initial_courts' => [[
                    'name' => 'Корт 1',
                    'environment' => 'outdoor',
                    'hoops_count' => 2,
                    'amenity_ids' => [],
                ]],
                'short_description' => 'Описание публичной площадки',
                'location' => $this->locationPayload('Москва, Тестовая улица, 1'),
            ]);

        $this->assertDatabaseHas('venues', [
            'name' => 'Публичная площадка',
            'raw_address' => 'Москва, Тестовая улица, 1',
        ]);

        $venue = Venue::query()->where('name', 'Публичная площадка')->firstOrFail();
        $response->assertRedirect(route('account.venues.edit', $venue->routeIdentifier()));
        $actor = $venue->creatorActor()->firstOrFail();

        $this->assertSame($user->id, $actor->user_id);
        $this->assertNull($actor->user_fingerprint_id);
    }

    public function test_guest_cannot_submit_venue(): void
    {
        $this
            ->post(route('venues.store'), [
                'name' => 'Гостевая площадка',
                'type' => VenueTypeEnum::STREET_COURT->value,
                'initial_courts' => [[
                    'name' => 'Корт 1',
                    'environment' => 'outdoor',
                    'hoops_count' => 2,
                    'amenity_ids' => [],
                ]],
                'short_description' => 'Описание гостевой площадки',
                'location' => $this->locationPayload('Москва, Тестовая улица, 2'),
            ])
            ->assertRedirect(route('login'));

        $this->assertDatabaseMissing('venues', ['name' => 'Гостевая площадка']);
    }

    public function test_unconfirmed_user_can_submit_venue_from_public_create_page(): void
    {
        $user = User::factory()->create([
            'status' => UserStatusEnum::UNCONFIRMED,
        ]);

        $this
            ->actingAs($user)
            ->from(route('venues.create'))
            ->post(route('venues.store'), [
                'name' => 'Черновик площадки',
                'type' => VenueTypeEnum::STREET_COURT->value,
                'initial_courts' => [[
                    'name' => 'Корт 1',
                    'environment' => 'outdoor',
                    'hoops_count' => 2,
                    'amenity_ids' => [],
                ]],
                'short_description' => 'Описание',
                'location' => $this->locationPayload('Москва, Тестовая улица, 2'),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('venues', [
            'name' => 'Черновик площадки',
        ]);

        $venue = Venue::query()->where('name', 'Черновик площадки')->firstOrFail();
        $actor = $venue->creatorActor()->firstOrFail();

        $this->assertSame($user->id, $actor->user_id);
        $this->assertNull($actor->user_fingerprint_id);
    }

    public function test_show_page_prefers_current_user_venue_when_alias_has_duplicates(): void
    {
        $user = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $userActor = app(CurrentActorResolver::class)->resolve($user, null);
        $otherUser = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $otherUserActor = app(CurrentActorResolver::class)->resolve($otherUser, null);

        Venue::factory()->create([
            'created_by_actor_id' => $otherUserActor->id,
            'name' => 'Чужая версия площадки',
            'alias' => 'shared-alias',
            'status' => VenueStatusEnum::UNCONFIRMED,
        ]);
        Venue::factory()->create([
            'created_by_actor_id' => $userActor->id,
            'name' => 'Моя версия площадки',
            'alias' => 'shared-alias',
            'status' => VenueStatusEnum::UNCONFIRMED,
        ]);

        $this
            ->actingAs($user)
            ->get(route('venues.show', 'shared-alias'))
            ->assertOk()
            ->assertSee('Моя версия площадки')
            ->assertDontSee('Чужая версия площадки');
    }

    public function test_same_user_cannot_create_second_unconfirmed_duplicate_venue(): void
    {
        $user = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $actor = app(CurrentActorResolver::class)->resolve($user, null);
        $createVenue = app(CreateAccountVenueHandler::class);

        $createVenue->handle($actor, [
            'name' => 'Повторная площадка',
            'type' => VenueTypeEnum::STREET_COURT->value,
                'initial_courts' => [[
                    'name' => 'Корт 1',
                    'environment' => 'outdoor',
                    'hoops_count' => 2,
                    'amenity_ids' => [],
                ]],
            'short_description' => 'Первая заявка',
        ], $this->locationDto('Москва, Тестовая улица, 91', 55.7000000, 37.6000000));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Вы уже добавили площадку такого типа рядом с этой точкой.');

        $createVenue->handle($actor, [
            'name' => 'Повторная площадка',
            'type' => VenueTypeEnum::STREET_COURT->value,
                'initial_courts' => [[
                    'name' => 'Корт 1',
                    'environment' => 'outdoor',
                    'hoops_count' => 2,
                    'amenity_ids' => [],
                ]],
            'short_description' => 'Вторая заявка',
        ], $this->locationDto('Москва, Тестовая улица, 92', 55.7001000, 37.6001000));
    }

    public function test_different_users_can_create_unconfirmed_duplicate_venues(): void
    {
        $firstUser = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $secondUser = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $createVenue = app(CreateAccountVenueHandler::class);

        $firstVenue = $createVenue->handle(app(CurrentActorResolver::class)->resolve($firstUser, null), [
            'name' => 'Общая площадка',
            'type' => VenueTypeEnum::STREET_COURT->value,
                'initial_courts' => [[
                    'name' => 'Корт 1',
                    'environment' => 'outdoor',
                    'hoops_count' => 2,
                    'amenity_ids' => [],
                ]],
            'short_description' => 'Первая заявка',
        ], $this->locationDto('Москва, Тестовая улица, 93', 55.7000000, 37.6000000));
        $secondVenue = $createVenue->handle(app(CurrentActorResolver::class)->resolve($secondUser, null), [
            'name' => 'Общая площадка',
            'type' => VenueTypeEnum::STREET_COURT->value,
                'initial_courts' => [[
                    'name' => 'Корт 1',
                    'environment' => 'outdoor',
                    'hoops_count' => 2,
                    'amenity_ids' => [],
                ]],
            'short_description' => 'Вторая заявка',
        ], $this->locationDto('Москва, Тестовая улица, 93', 55.7000000, 37.6000000));

        $this->assertSame($firstVenue->alias, $secondVenue->alias);
        $this->assertNotSame($firstVenue->id, $secondVenue->id);
    }

    /** @return array<string, mixed> */
    public function test_representative_scenario_preserves_unconfirmed_status_and_offers_existing_verification_flow(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $response = $this->actingAs($user)->post(route('venues.store'), [
            'name' => 'Площадка представителя',
            'type' => VenueTypeEnum::STREET_COURT->value,
                'initial_courts' => [[
                    'name' => 'Корт 1',
                    'environment' => 'outdoor',
                    'hoops_count' => 2,
                    'amenity_ids' => [],
                ]],
            'creation_role' => 'representative',
            'location' => $this->locationPayload('Москва, Улица представителя, 1'),
        ]);

        $venue = Venue::query()->where('name', 'Площадка представителя')->firstOrFail();
        $response->assertRedirect(route('account.venues.edit', $venue->routeIdentifier()));
        $claim = VenueOwnershipClaim::query()->where('venue_id', $venue->id)->sole();
        $this->assertSame(VenueOwnershipClaimStatusEnum::DRAFT, $claim->status);
        $this->assertNull($claim->submitted_at);
        $this->assertSame(VenueStatusEnum::UNCONFIRMED, $venue->status);
        $this->assertDatabaseMissing('venue_ownerships', ['venue_id' => $venue->id]);
        $this->get(route('account.venues.edit', $venue->routeIdentifier()))->assertOk()
            ->assertSee(route('account.venue-ownership.show', $claim));
    }

    public function test_unknown_creation_scenario_cannot_create_a_venue(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($user)->post(route('venues.store'), [
            'name' => 'Площадка с неверным сценарием',
            'type' => VenueTypeEnum::STREET_COURT->value,
                'initial_courts' => [[
                    'name' => 'Корт 1',
                    'environment' => 'outdoor',
                    'hoops_count' => 2,
                    'amenity_ids' => [],
                ]],
            'creation_role' => 'owner',
            'location' => $this->locationPayload('Москва, Улица представителя, 1'),
        ])->assertSessionHasErrors('creation_role');

        $this->assertDatabaseMissing('venues', ['name' => 'Площадка с неверным сценарием']);
    }

    public function test_manual_address_without_suggestion_selection_is_rejected(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $location = $this->locationPayload('Москва, Керамический проезд, 49Б');
        $location['address_selected'] = '';

        $this->actingAs($user)->post(route('venues.store'), [
            'name' => 'Проверка ручного адреса',
            'type' => VenueTypeEnum::STREET_COURT->value,
            'creation_role' => 'contributor',
            'initial_courts' => [[
                'name' => 'Корт 1',
                'environment' => 'outdoor',
                'hoops_count' => 2,
            ]],
            'location' => $location,
        ])->assertSessionHasErrors('location.address_selected');

        $this->assertDatabaseMissing('venues', ['name' => 'Проверка ручного адреса']);
    }

    public function test_create_venue_persists_each_optional_dimension_pair(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($user)->postJson(route('venues.store'), [
            'name' => 'Площадка с размерами',
            'type' => VenueTypeEnum::STREET_COURT->value,
            'initial_courts' => [
                ['name' => 'Полный корт', 'environment' => 'outdoor', 'hoops_count' => 2, 'length_meters' => 28, 'width_meters' => 15],
                ['name' => 'Стритбол', 'environment' => 'outdoor', 'hoops_count' => 1, 'length_meters' => 11, 'width_meters' => 15],
                ['name' => 'Неизвестные размеры', 'environment' => 'indoor'],
            ],
            'location' => $this->locationPayload('Москва, Тестовая улица, 1245'),
        ])->assertCreated();
        $venue = Venue::query()->where('name', 'Площадка с размерами')->sole();
        $this->assertDatabaseHas('venue_courts', ['venue_id' => $venue->id, 'name' => 'Полный корт', 'length_meters' => 28, 'width_meters' => 15]);
        $this->assertDatabaseHas('venue_courts', ['venue_id' => $venue->id, 'name' => 'Стритбол', 'length_meters' => 11, 'width_meters' => 15]);
        $this->assertDatabaseHas('venue_courts', ['venue_id' => $venue->id, 'name' => 'Неизвестные размеры', 'length_meters' => null, 'width_meters' => null]);
    }

    public function test_create_persists_independent_court_visual_configuration_and_legacy_nulls(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($user)->postJson(route('venues.store'), [
            'name' => 'Площадка с визуальными настройками',
            'type' => VenueTypeEnum::STREET_COURT->value,
            'initial_courts' => [
                ['name' => 'Зал', 'environment' => 'indoor', 'ceiling_height_meters' => 7.5,
                    'marking_condition' => 'good',
                    'visual_settings' => ['mount' => 'ceiling', 'board' => 'glass', 'surface_color' => '#AABBCC', 'key_fill' => '0', 'windows' => true]],
                ['name' => 'Корт', 'environment' => 'outdoor', 'marking_condition' => 'none',
                    'visual_settings' => ['mount' => 'mobile', 'board' => 'opaque', 'padding' => false]],
                ['name' => 'Старый формат', 'environment' => 'indoor'],
            ],
            'location' => $this->locationPayload('Москва, Тестовая улица, 1245'),
        ])->assertCreated();

        $venue = Venue::query()->where('name', 'Площадка с визуальными настройками')->sole();
        $hall = $venue->courts()->where('name', 'Зал')->sole();
        $court = $venue->courts()->where('name', 'Корт')->sole();
        $legacy = $venue->courts()->where('name', 'Старый формат')->sole();
        $this->assertSame('7.50', $hall->ceiling_height_meters);
        $this->assertSame('good', $hall->marking_condition->value);
        $this->assertSame('#aabbcc', $hall->visual_settings['surface_color']);
        $this->assertFalse($hall->visual_settings['key_fill']);
        $this->assertTrue($hall->visual_settings['windows']);
        $this->assertSame('mobile', $court->visual_settings['mount']);
        $this->assertFalse($court->visual_settings['padding']);
        $this->assertSame('none', $court->marking_condition->value);
        $this->assertNull($court->ceiling_height_meters);
        $this->assertNull($legacy->visual_settings);
        $this->assertNull($legacy->marking_condition);
        $this->assertNull($legacy->ceiling_height_meters);
    }

    public function test_create_persists_r53_wall_inheritance_and_text_banner(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($user)->postJson(route('venues.store'), [
            'name' => 'Зал r5.3 с баннером',
            'type' => VenueTypeEnum::STREET_COURT->value,
            'initial_courts' => [
                ['name' => 'Зал', 'environment' => 'indoor', 'length_meters' => 28,
                    'width_meters' => 15, 'ceiling_height_meters' => 7.5,
                    'visual_settings' => [
                        'windows' => true,
                        'walls' => [
                            'long_1' => ['mode' => 'two', 'bottom_color' => '#AABBCC', 'top_color' => '#FFFFFF', 'bottom_percent' => '35'],
                            'long_2' => ['mode' => 'inherit'],
                            'end_1' => ['mode' => 'single', 'bottom_color' => '#123456'],
                        ],
                        'banner' => ['mode' => 'text', 'wall' => 'end_2', 'width_meters' => 4, 'height_meters' => 1,
                            'text' => 'MSKBA', 'background_color' => '#FF7700', 'text_color' => '#FFFFFF'],
                    ]],
                ['name' => 'Корт', 'environment' => 'outdoor',
                    'visual_settings' => ['windows' => true, 'walls' => ['long_1' => ['mode' => 'single', 'bottom_color' => '#ABCDEF']],
                        'banner' => ['mode' => 'none']]],
            ],
            'location' => $this->locationPayload('Москва, Тестовая улица, 1245'),
        ])->assertCreated();
        $venue = Venue::query()->where('name', 'Зал r5.3 с баннером')->sole();
        $hall = $venue->courts()->where('name', 'Зал')->sole();
        $this->assertSame(['mode' => 'two', 'bottom_color' => '#aabbcc', 'top_color' => '#ffffff', 'bottom_percent' => 35], $hall->visual_settings['walls']['long_1']);
        $this->assertArrayNotHasKey('long_2', $hall->visual_settings['walls']);
        $this->assertSame(['mode' => 'single', 'bottom_color' => '#123456'], $hall->visual_settings['walls']['end_1']);
        $this->assertSame('MSKBA', $hall->visual_settings['banner']['text']);
        $this->assertSame('end_2', $hall->visual_settings['banner']['wall']);
        $this->assertSame('#ff7700', $hall->visual_settings['banner']['background_color']);
        $this->assertNull($venue->courts()->where('name', 'Корт')->sole()->visual_settings);
        $this->assertCount(0, $hall->media);
    }

    public function test_create_r53_banner_image_is_separate_court_media(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $file = \Illuminate\Http\UploadedFile::fake()->image('logo.png', 120, 60);
        $response = $this->actingAs($user)->post(route('venues.store'), [
            'name' => 'Зал r5.3 с изображением',
            'type' => VenueTypeEnum::STREET_COURT->value,
            'initial_courts' => [
                0 => ['name' => 'Корт', 'environment' => 'outdoor'],
                4 => ['name' => 'Зал', 'environment' => 'indoor', 'length_meters' => 28,
                    'width_meters' => 15, 'ceiling_height_meters' => 7.5,
                    'visual_settings' => ['banner' => ['mode' => 'image', 'wall' => 'long_2', 'width_meters' => 4, 'height_meters' => 2]],
                    'banner_image' => $file],
            ],
            'location' => $this->locationPayload('Москва, Тестовая улица, 1245'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('warning', null);
        $venue = Venue::query()->where('name', 'Зал r5.3 с изображением')->sole();
        $hall = $venue->courts()->where('name', 'Зал')->sole();
        $media = $hall->media()->where('collection', 'court_banner')->sole();
        $this->assertSame('image/webp', $media->mime);
        $this->assertSame(120, $media->width);
        $this->assertSame(60, $media->height);
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists($media->path);
        $this->assertCount(0, $venue->courts()->where('name', 'Корт')->sole()->media);
        $this->assertCount(0, $hall->media()->where('collection', 'gallery')->get());
        $this->assertSame('image', $hall->visual_settings['banner']['mode']);
        $this->assertArrayNotHasKey('banner_image', $hall->visual_settings);
    }

    public function test_create_r60_selective_markings_and_bench_orientation(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $payload = [
            'name' => 'Зал r6.0',
            'type' => VenueTypeEnum::STREET_COURT->value,
            'initial_courts' => [
                ['name' => 'Корт', 'environment' => 'outdoor', 'marking_condition' => 'good',
                    'visual_settings' => ['center_circle' => 'outline', 'three_point' => false, 'key_marking' => false, 'bench_position' => 'short']],
                ['name' => 'Зал', 'environment' => 'indoor', 'visual_settings' => ['center_circle' => 'none', 'bench_position' => 'short_end_1_left',
                        'line_color' => '#000000', 'three_point_color_mode' => 'inherit', 'three_point_color' => '#FF0000',
                        'key_line_color_mode' => 'custom', 'key_line_color' => '#AABBCC', 'free_throw_inner' => 'dashed',
                        'inner_marking' => 'volleyball', 'inner_marking_length' => 18, 'inner_marking_width' => 9, 'inner_marking_color' => '#FF0000',
                        'entrance' => ['enabled' => true, 'wall' => 'end_1', 'width_meters' => 1.2, 'height_meters' => 2.1, 'position_percent' => 25]]],
            ],
            'location' => $this->locationPayload('Москва, Тестовая улица, 1245'),
        ];
        $this->actingAs($user)->postJson(route('venues.store'), $payload)->assertCreated();
        $venue = Venue::query()->where('name', 'Зал r6.0')->sole();
        $visual = $venue->courts()->where('name', 'Корт')->sole()->visual_settings;
        $this->assertSame('outline', $visual['center_circle']);
        $this->assertFalse($visual['center_fill']);
        $this->assertFalse($visual['three_point']);
        $this->assertFalse($visual['key_marking']);
        $this->assertSame('short', $visual['bench_position']);
        $hallVisual = $venue->courts()->where('name', 'Зал')->sole()->visual_settings;
        $this->assertSame('none', $hallVisual['center_circle']);
        $this->assertSame('short_end_1_left', $hallVisual['bench_position']);
        $this->assertArrayNotHasKey('three_point_color', $hallVisual);
        $this->assertSame('#aabbcc', $hallVisual['key_line_color']);
        $this->assertSame('dashed', $hallVisual['free_throw_inner']);
        $this->assertSame('volleyball', $hallVisual['inner_marking']);
        $this->assertSame('#ff0000', $hallVisual['inner_marking_color']);
        $this->assertSame('end_1', $hallVisual['entrance']['wall']);
        $this->assertEquals(1.2, $hallVisual['entrance']['width_meters']);
        $this->assertSame(25, $hallVisual['entrance']['position_percent']);
        $payload['initial_courts'][0]['visual_settings']['bench_position'] = 'invalid';
        $this->postJson(route('venues.store'), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('initial_courts.0.visual_settings.bench_position');
    }

    public function test_create_r56_center_logo_and_separate_media(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $logo = ['enabled' => 1, 'background_mode' => 'solid', 'background_color' => '#ABCDEF',
            'circle_size' => 3.6, 'logo_scale' => 180, 'rotation_deg' => -45, 'allow_overflow' => 1];
        $payload = [
            'name' => 'Зал r5.6',
            'type' => VenueTypeEnum::STREET_COURT->value,
            'initial_courts' => [
                ['name' => 'Корт', 'environment' => 'outdoor'],
                ['name' => 'Зал', 'environment' => 'indoor', 'length_meters' => 28, 'width_meters' => 15,
                    'visual_settings' => ['center_logo' => $logo]],
            ],
            'location' => $this->locationPayload('Москва, Тестовая улица, 1245'),
        ];
        $this->actingAs($user)->postJson(route('venues.store'), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors(['initial_courts.1.center_logo_image']);
        $payload['initial_courts'][1]['center_logo_image'] = \Illuminate\Http\UploadedFile::fake()->image('logo.png', 120, 60);
        $this->actingAs($user)->post(route('venues.store'), $payload, ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('warning', null);
        $venue = Venue::query()->where('name', 'Зал r5.6')->sole();
        $hall = $venue->courts()->where('name', 'Зал')->sole();
        $this->assertSame('#abcdef', $hall->visual_settings['center_logo']['background_color']);
        $this->assertSame(180, $hall->visual_settings['center_logo']['logo_scale']);
        $this->assertSame(-45, $hall->visual_settings['center_logo']['rotation_deg']);
        $this->assertTrue($hall->visual_settings['center_logo']['allow_overflow']);
        $media = $hall->media()->where('collection', 'court_center_logo')->sole();
        $this->assertSame('image/webp', $media->mime);
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists($media->path);
        $this->assertCount(0, $venue->courts()->where('name', 'Корт')->sole()->media);
    }

    public function test_create_r54_transparent_text_and_image_banners(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $png = imagecreatetruecolor(120, 60);
        imagealphablending($png, false);
        imagesavealpha($png, true);
        imagefill($png, 0, 0, imagecolorallocatealpha($png, 0, 0, 0, 127));
        imagefilledrectangle($png, 40, 20, 80, 40, imagecolorallocate($png, 255, 0, 0));
        ob_start();
        imagepng($png);
        $contents = ob_get_clean();
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('graffiti.png', $contents);
        $base = ['wall' => 'long_1', 'width_meters' => 4, 'height_meters' => 2, 'background_mode' => 'transparent'];
        $this->actingAs($user)->post(route('venues.store'), [
            'name' => 'Прозрачные баннеры r5.4',
            'type' => VenueTypeEnum::STREET_COURT->value,
            'initial_courts' => [
                ['name' => 'Текст', 'environment' => 'indoor', 'visual_settings' => ['banner' => $base + ['mode' => 'text', 'text' => 'MSKBA', 'text_color' => '#FFFFFF']]],
                ['name' => 'Граффити', 'environment' => 'indoor', 'visual_settings' => ['banner' => $base + ['mode' => 'image']], 'banner_image' => $file],
            ],
            'location' => $this->locationPayload('Москва, Тестовая улица, 1245'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('warning', null);
        $venue = Venue::query()->where('name', 'Прозрачные баннеры r5.4')->sole();
        foreach ($venue->courts as $court) {
            $this->assertSame('transparent', $court->visual_settings['banner']['background_mode']);
            $this->assertArrayNotHasKey('background_color', $court->visual_settings['banner']);
        }
        $media = $venue->courts()->where('name', 'Граффити')->sole()->media()->where('collection', 'court_banner')->sole();
        $this->assertSame('image/webp', $media->mime);
        $webp = imagecreatefromstring(\Illuminate\Support\Facades\Storage::disk('public')->get($media->path));
        $this->assertNotFalse($webp);
        $this->assertSame(127, (imagecolorat($webp, 0, 0) >> 24) & 127);
        $this->assertSame(0, (imagecolorat($webp, 60, 30) >> 24) & 127);
    }

    public function test_create_r53_rejects_invalid_walls_banner_size_and_missing_image(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $payload = [
            'name' => 'Некорректный зал r5.3',
            'type' => VenueTypeEnum::STREET_COURT->value,
            'initial_courts' => [['name' => 'Зал', 'environment' => 'indoor',
                'length_meters' => 28, 'width_meters' => 15, 'ceiling_height_meters' => 7.5,
                'visual_settings' => ['windows' => true,
                    'walls' => ['long_1' => ['mode' => 'two', 'bottom_color' => '#FFFFFF', 'bottom_percent' => 100]],
                    'banner' => ['mode' => 'image', 'wall' => 'long_1', 'width_meters' => 4, 'height_meters' => 1]]]],
            'location' => $this->locationPayload('Москва, Тестовая улица, 1245'),
        ];
        $this->actingAs($user)->postJson(route('venues.store'), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors(['initial_courts.0.visual_settings.walls.long_1.top_color',
                'initial_courts.0.visual_settings.walls.long_1.bottom_percent', 'initial_courts.0.banner_image']);
        $payload['initial_courts'][0]['visual_settings']['walls'] = [];
        $payload['initial_courts'][0]['visual_settings']['banner'] = [
            'mode' => 'text', 'wall' => 'long_1', 'width_meters' => 29, 'height_meters' => 6,
            'text' => 'MSKBA', 'background_color' => '#FFFFFF', 'text_color' => '#000000',
        ];
        $this->actingAs($user)->postJson(route('venues.store'), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors(['initial_courts.0.visual_settings.banner.width_meters',
                'initial_courts.0.visual_settings.banner.height_meters']);
        $this->assertDatabaseMissing('venues', ['name' => $payload['name']]);
    }

    public function test_create_rejects_unknown_visual_keys_and_invalid_values(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $payload = [
            'name' => 'Неверная визуальная конфигурация',
            'type' => VenueTypeEnum::STREET_COURT->value,
            'initial_courts' => [['name' => 'Корт', 'environment' => 'outdoor',
                'visual_settings' => ['camera' => 1, 'surface_color' => 'red', 'mount' => 'invalid']]],
            'location' => $this->locationPayload('Москва, Тестовая улица, 1245'),
        ];
        $this->actingAs($user)->postJson(route('venues.store'), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors(['initial_courts.0.visual_settings', 'initial_courts.0.visual_settings.surface_color', 'initial_courts.0.visual_settings.mount']);
        $this->assertDatabaseMissing('venues', ['name' => $payload['name']]);
    }

    public function test_create_rejects_incomplete_or_out_of_range_dimension_pair(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $payload = [
            'name' => 'Некорректные размеры',
            'type' => VenueTypeEnum::STREET_COURT->value,
            'initial_courts' => [['name' => 'Корт', 'environment' => 'outdoor', 'length_meters' => 28]],
            'location' => $this->locationPayload('Москва, Тестовая улица, 1246'),
        ];
        $this->actingAs($user)->postJson(route('venues.store'), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('initial_courts.0.width_meters');
        $payload['initial_courts'][0]['width_meters'] = 201;
        $this->actingAs($user)->postJson(route('venues.store'), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('initial_courts.0.width_meters');
        $this->assertDatabaseMissing('venues', ['name' => 'Некорректные размеры']);
    }

    private function locationPayload(string $rawAddress): array
    {
        $offset = (abs(crc32($rawAddress)) % 10_000) / 1_000_000;

        return [
            'raw_address' => $rawAddress,
            'address_selected' => '1',
            'city' => 'Москва',
            'street' => 'Тестовая улица',
            'building' => '1',
            'latitude' => 55.7 + $offset,
            'longitude' => 37.6 + $offset,
        ];
    }

    private function locationDto(string $rawAddress, float $latitude, float $longitude): CreateLocationDTO
    {
        return new CreateLocationDTO(
            rawAddress: $rawAddress,
            city: 'Москва',
            street: 'Тестовая улица',
            building: '1',
            latitude: $latitude,
            longitude: $longitude,
        );
    }
}
