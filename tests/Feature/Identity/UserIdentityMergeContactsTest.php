<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Services\UserIdentityMergeContacts;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Vk\Domain\Models\VkAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class UserIdentityMergeContactsTest extends TestCase
{
    use RefreshDatabase;

    public function test_combines_unique_contacts_and_prefers_confirmed_duplicates(): void
    {
        $primary = User::factory()->create();
        $source = User::factory()->create();
        $main = $primary->contacts()->create([
            'type' => 'email', 'value' => 'main@example.test',
            'verified_at' => now(), 'is_primary' => true,
        ]);
        $extra = $source->contacts()->create([
            'type' => 'email', 'value' => 'extra@example.test',
            'verified_at' => now(), 'is_primary' => true,
        ]);
        $pending = $primary->contacts()->create([
            'type' => 'phone', 'value' => '+79990001234',
        ]);
        $confirmed = $source->contacts()->create([
            'type' => 'phone', 'value' => '89990001234', 'verified_at' => now(),
        ]);
        DB::transaction(function () use ($primary, $source): void {
            app(UserIdentityMergeContacts::class)->combineLocked($primary, [$primary->id], [$source->id]);
            $source->forceFill(['canonical_user_id' => $primary->id])->save();
        });

        $contacts = $primary->fresh()->identityContactsQuery();
        $this->assertSame(3, (clone $contacts)->count());
        $this->assertSame(3, (clone $contacts)->whereNotNull('verified_at')->count());
        $this->assertSame($main->id, (clone $contacts)->where('is_primary', true)->sole()->id);
        $this->assertFalse($extra->fresh()->is_primary);
        $this->assertSoftDeleted($pending);
        $this->assertNotNull($confirmed->fresh()->verified_at);
    }

    public function test_distinct_social_records_are_preserved_with_existing_primary_priority(): void
    {
        $primary = User::factory()->create();
        $source = User::factory()->create();
        foreach ([
            TelegramAccount::class => 'telegram_user_id',
            VkAccount::class => 'vk_user_id',
        ] as $model => $field) {
            $first = $model::query()->create(['user_id' => $primary->id, $field => 100001]);
            $second = $model::query()->create(['user_id' => $source->id, $field => 100002]);
            DB::transaction(fn () => app(UserIdentityMergeContacts::class)->combineLocked($primary, [$primary->id], [$source->id]));
            $this->assertSame($primary->id, $first->fresh()->user_id);
            $this->assertSame($primary->id, $second->fresh()->user_id);
            $this->assertNull($first->fresh()->identity_merged_at);
            $this->assertNotNull($second->fresh()->identity_merged_at);
            $this->assertSame(2, $model::query()->where('user_id', $primary->id)->count());
        }
        $this->assertSame(100001, (int) $primary->fresh()->telegramAccount->telegram_user_id);
        $this->assertSame(100001, (int) $primary->fresh()->vkAccount->vk_user_id);
    }

    public function test_equal_email_retains_confirmed_row_and_distinct_pending_contacts_remain(): void
    {
        $primary = User::factory()->create();
        $source = User::factory()->create();
        $duplicate = $primary->contacts()->create(['type' => 'email', 'value' => 'same@example.test', 'is_primary' => true]);
        $confirmed = $source->contacts()->create(['type' => 'email', 'value' => 'same@example.test', 'verified_at' => now()]);
        $other = $primary->contacts()->create(['type' => 'email', 'value' => 'other@example.test']);
        DB::transaction(function () use ($primary, $source): void {
            app(UserIdentityMergeContacts::class)->combineLocked($primary, [$primary->id], [$source->id]);
            $source->forceFill(['canonical_user_id' => $primary->id])->save();
        });
        $this->assertSoftDeleted($duplicate);
        $this->assertNotNull($confirmed->fresh()->verified_at);
        $this->assertTrue($confirmed->fresh()->is_primary);
        $this->assertNull($other->fresh()->verified_at);
        $this->assertSame(2, $primary->fresh()->identityContactsQuery()->count());
    }

    public function test_source_primary_duplicate_does_not_replace_existing_verified_primary(): void
    {
        $primary = User::factory()->create();
        $source = User::factory()->create();
        $extra = $primary->contacts()->create([
            'type' => 'phone', 'value' => '+79990001234', 'verified_at' => now(),
        ]);
        $main = $primary->contacts()->create([
            'type' => 'email', 'value' => 'main@example.test', 'verified_at' => now(), 'is_primary' => true,
        ]);
        $duplicate = $source->contacts()->create([
            'type' => 'phone', 'value' => '89990001234', 'verified_at' => now(), 'is_primary' => true,
        ]);
        DB::transaction(function () use ($primary, $source): void {
            app(UserIdentityMergeContacts::class)->combineLocked($primary, [$primary->id], [$source->id]);
            $source->forceFill(['canonical_user_id' => $primary->id])->save();
        });
        $this->assertSame($main->id, $primary->fresh()->identityContactsQuery()->where('is_primary', true)->sole()->id);
        $this->assertFalse($extra->fresh()->is_primary);
        $this->assertSoftDeleted($duplicate);
    }
}
