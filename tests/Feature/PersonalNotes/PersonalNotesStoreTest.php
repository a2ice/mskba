<?php

namespace Tests\Feature\PersonalNotes;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\PersonalNotes\Application\Services\PersonalNotesStore;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class PersonalNotesStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_dictionary_and_notes_are_reusable_and_isolated(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $store = app(PersonalNotesStore::class);

        $store->replace($alice, 'venue', 100, [' Удобный   зал ', 'УДОБНЫЙ ЗАЛ'], 'Моя заметка');
        $store->replace($alice, 'event', 200, ['удобный зал'], null);
        $store->replace($bob, 'venue', 100, ['Другой тег'], 'Чужая заметка');

        $this->assertDatabaseCount('personal_tags', 2);
        $this->assertDatabaseCount('personal_note_tag', 3);
        $this->assertSame(['Удобный зал'], $store->read($alice, 'venue', 100)['tags']);
        $this->assertSame('Моя заметка', $store->read($alice, 'venue', 100)['comment']);
        $this->assertSame('Чужая заметка', $store->read($bob, 'venue', 100)['comment']);
        $this->assertSame(['Удобный зал'], $store->suggest($alice, 'УДОБ'));
        $this->assertSame([], $store->suggest($bob, 'УДОБ'));
        $this->assertSame([100], $store->markedIds($alice, 'venue', [100, 200]));
        $this->assertSame([], $store->markedIds($bob, 'event', [200]));
        $this->assertSame(['venue', 'event'], array_column($store->candidatesForTag($alice, 'удобный зал'), 'type'));
        $this->assertSame([], $store->candidatesForTag($bob, 'удобный зал'));
    }

    public function test_independent_edits_and_clear_leave_the_dictionary_reusable(): void
    {
        $owner = User::factory()->create();
        $store = app(PersonalNotesStore::class);
        $store->replace($owner, 'team', 10, ['Тег'], 'Заметка');
        $this->assertSame(['tags' => [], 'comment' => 'Заметка', 'has_data' => true],
            $store->replace($owner, 'team', 10, [], 'Заметка'));
        $this->assertSame(['tags' => ['Тег'], 'comment' => null, 'has_data' => true],
            $store->replace($owner, 'team', 10, ['тег'], null));
        $this->assertSame(['tags' => [], 'comment' => null, 'has_data' => false],
            $store->replace($owner, 'team', 10, [], '   '));
        $this->assertDatabaseCount('personal_notes', 0);
        $this->assertDatabaseCount('personal_note_tag', 0);
        $this->assertSame(['Тег'], $store->suggest($owner));
    }

    public function test_normalization_and_literal_prefix_search(): void
    {
        $owner = User::factory()->create();
        $store = app(PersonalNotesStore::class);
        $store->replace($owner, 'venue', 1, ["Cafe\u{0301}", 'CAFÉ', '100%', '1000'], null);

        $this->assertDatabaseCount('personal_tags', 3);
        $this->assertSame(['Café'], $store->suggest($owner, 'CAFÉ'));
        $this->assertSame(['100%'], $store->suggest($owner, '100%'));

        $this->expectException(ValidationException::class);
        $store->replace($owner, 'venue', 1, ['   '], null);
    }

    public function test_catalog_subquery_matches_all_selected_tags_only_for_owner_and_type(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $store = app(PersonalNotesStore::class);
        $store->replace($alice, 'venue', 100, ['Рядом', 'Хороший зал'], null);
        $store->replace($alice, 'venue', 101, ['Рядом'], null);
        $store->replace($alice, 'event', 200, ['Рядом', 'Хороший зал'], null);
        $store->replace($bob, 'venue', 102, ['Рядом', 'Хороший зал'], null);
        $store->replace($alice, 'venue', 103, [], 'Только комментарий');

        $ids = fn ($user, $type, $tags) => $store->catalogEntityIds($user, $type, $tags)
            ->orderBy('personal_notes.entity_id')->pluck('personal_notes.entity_id')->map(fn ($id) => (int) $id)->all();

        $this->assertSame([100, 101], $ids($alice, 'venue', ['РЯДОМ']));
        $this->assertSame([100], $ids($alice, 'venue', [' рядом ', 'Хороший зал', 'РЯДОМ']));
        $this->assertSame([200], $ids($alice, 'event', ['Рядом']));
        $this->assertSame([102], $ids($bob, 'venue', ['Рядом', 'Хороший зал']));
        $this->assertSame([], $ids($alice, 'venue', ['Рядом', 'Неизвестный тег']));
    }

    public function test_database_rejects_link_to_another_owners_tag(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $store = app(PersonalNotesStore::class);
        $store->replace($alice, 'venue', 100, [], 'Личная заметка');
        $store->replace($bob, 'venue', 100, ['Тег'], null);

        $this->expectException(QueryException::class);
        DB::table('personal_note_tag')->insert([
            'user_id' => $alice->id,
            'personal_note_id' => DB::table('personal_notes')->where('user_id', $alice->id)->value('id'),
            'personal_tag_id' => DB::table('personal_tags')->where('user_id', $bob->id)->value('id'),
        ]);
    }
}
