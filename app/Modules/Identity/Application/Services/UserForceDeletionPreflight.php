<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\Profile;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A deliberately narrow deletion plan. Never rely on a blind cascade:
 * every referencing row must be owned disposable data or an explicitly
 * retained relation. Other dependencies fail closed with their table name.
 */
final class UserForceDeletionPreflight
{
    /** @return array<string, list<int|string>> */
    public function plan(User $user): array
    {
        // Row locks on the user and owned parents serialize FK-backed
        // writes. Polymorphic and legacy references need an explicit barrier
        // because they may not have a database foreign key.
        $this->lockUnconstrainedReferenceTables();

        $id = (int) $user->id;
        $plan = ['users' => [$id]];
        foreach ([
            'profiles', 'user_consents', 'user_participation_roles',
            'user_privacy_settings', 'user_operational_permissions',
            'user_fingerprint_user', 'player_profiles', 'telegram_accounts',
            'vk_accounts',
        ] as $table) {
            $plan[$table] = $this->ids(DB::table($table)->where('user_id', $id));
        }

        $plan['player_profile_positions'] = $this->ids(DB::table('player_profile_positions')
            ->whereIn('player_profile_id', $plan['player_profiles']));
        $plan['player_self_assessments'] = $this->ids(DB::table('player_self_assessments')
            ->whereIn('player_profile_id', $plan['player_profiles']));
        $plan['user_privacy_setting_allowed_users'] = $this->ids(DB::table('user_privacy_setting_allowed_users')
            ->whereIn('privacy_setting_id', $plan['user_privacy_settings'])->orWhere('allowed_user_id', $id));

        // Trust is revocable social data, not a financial or contractual
        // obligation. Explicitly delete both directions and their history.
        $plan['user_trust_connections'] = $this->ids(DB::table('user_trust_connections')
            ->where(fn (Builder $q) => $q->where('owner_user_id', $id)->orWhere('trusted_user_id', $id)));
        $plan['user_trust_connection_events'] = $this->ids(DB::table('user_trust_connection_events')
            ->whereIn('connection_id', $plan['user_trust_connections']));

        $plan['contacts'] = $this->ids(DB::table('contacts')
            ->whereIn('contactable_type', ['user', User::class])->where('contactable_id', $id));
        $plan['contact_verifications'] = $this->ids(DB::table('contact_verifications')
            ->whereIn('contact_id', $plan['contacts']));
        $plan['personal_access_tokens'] = $this->ids(DB::table('personal_access_tokens')
            ->whereIn('tokenable_type', ['user', User::class])->where('tokenable_id', $id));
        $plan['sessions'] = $this->ids(DB::table('sessions')->where('user_id', $id));
        $wallets = DB::table('wallets')->where('owner_type', 'user')->where('owner_id', $id);
        if ((clone $wallets)->where(fn (Builder $q) => $q
            ->where('real_balance_minor', '!=', 0)->orWhere('bonus_balance_minor', '!=', 0))->exists()) {
            throw new UserCannotBeChangedException('Полное удаление недоступно: у пользователя есть средства в кошельке.');
        }
        $plan['wallets'] = $this->ids($wallets);

        // Audit actors remain for the immutable audit trail. Their FK becomes
        // NULL on deletion. Other business references to these actors block.
        $actors = $this->ids(DB::table('actors')->where('user_id', $id));

        $schema = DB::getDriverName() === 'pgsql'
            ? DB::selectOne('SELECT current_schema() AS name')->name
            : 'main';
        $tables = Schema::getTableListing($schema, false);
        foreach ($tables as $table) {
            $retainedTrustActor = false;
            foreach (Schema::getForeignKeys($table) as $foreign) {
                $parent = $foreign['foreign_table'];
                $parentIds = $parent === 'actors' ? $actors : ($plan[$parent] ?? []);
                if ($parentIds === []) {
                    continue;
                }
                if ($foreign['foreign_columns'] !== ['id'] || count($foreign['columns']) !== 1) {
                    throw new UserCannotBeChangedException('Полное удаление недоступно: непроверенная связь '.$table.'.');
                }
                $column = $foreign['columns'][0];
                if ($parent === 'users' && $column === 'user_id'
                    && in_array($table, ['actors', 'acquisition_visits'], true)
                    && strtolower((string) $foreign['on_delete']) === 'set null') {
                    continue;
                }
                if ($parent === 'users' && $table === 'user_trust_connection_events'
                    && $column === 'actor_user_id' && strtolower((string) $foreign['on_delete']) === 'set null') {
                    // Preserve unrelated edges' history without the deleted actor.
                    $retainedTrustActor = true;
                    continue;
                }
                if ($parent === 'actors' && $table === 'audit_logs' && $column === 'actor_id') {
                    continue;
                }
                $this->assertNoUnplannedRows($table, DB::table($table)->whereIn($column, $parentIds), $plan);
            }

            // Legacy and polymorphic references may lack database constraints.
            $columns = Schema::getColumnListing($table);
            foreach ($columns as $column) {
                if ($table !== 'audit_logs'
                    && ($column === 'user_id' || str_ends_with($column, '_user_id'))
                    && ! in_array($column, ['telegram_user_id', 'vk_user_id'], true)
                    && ! ($column === 'user_id' && in_array($table, ['actors', 'acquisition_visits'], true))
                    && ! ($column === 'actor_user_id' && $retainedTrustActor)) {
                    $this->assertNoUnplannedRows($table, DB::table($table)->where($column, $id), $plan);
                }
                if ($table !== 'audit_logs' && $actors !== []
                    && ($column === 'actor_id' || str_ends_with($column, '_actor_id'))) {
                    $this->assertNoUnplannedRows($table, DB::table($table)->whereIn($column, $actors), $plan);
                }
                if ($table !== 'audit_logs' && str_ends_with($column, '_type')) {
                    $idColumn = substr($column, 0, -5).'_id';
                    if (in_array($idColumn, $columns, true)) {
                        $this->assertNoUnplannedRows($table, DB::table($table)
                            ->whereIn($column, ['user', User::class])->where($idColumn, $id), $plan);

                        // Avatars and profile media use the profile morph,
                        // not the user morph. Never orphan files by deleting
                        // the profile while a retained media record exists.
                        if ($plan['profiles'] !== []) {
                            $this->assertNoUnplannedRows($table, DB::table($table)
                                ->whereIn($column, ['profile', Profile::class])
                                ->whereIn($idColumn, $plan['profiles']), $plan);
                        }
                        if ($actors !== []) {
                            $this->assertNoUnplannedRows($table, DB::table($table)
                                ->whereIn($column, ['actor', Actor::class])
                                ->whereIn($idColumn, $actors), $plan);
                        }
                    }
                }
            }
        }

        return $plan;
    }

    private function lockUnconstrainedReferenceTables(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Permanent deletion preflight requires a transaction.');
        }
        if (DB::getDriverName() !== 'pgsql') {
            // SQLite serializes writers; the production path is PostgreSQL.
            return;
        }

        $schema = DB::selectOne('SELECT current_schema() AS name')->name;
        $tables = Schema::getTableListing($schema, false);
        $lockTables = [];
        foreach ($tables as $table) {
            if ($table === 'audit_logs') {
                continue;
            }

            $columns = Schema::getColumnListing($table);
            $foreignColumns = [];
            foreach (Schema::getForeignKeys($table) as $foreign) {
                if (count($foreign['columns']) === 1
                    && in_array($foreign['foreign_table'], ['users', 'actors'], true)) {
                    $foreignColumns[] = $foreign['columns'][0];
                }
            }

            foreach ($columns as $column) {
                $userReference = ($column === 'user_id' || str_ends_with($column, '_user_id'))
                    && ! in_array($column, ['telegram_user_id', 'vk_user_id'], true);
                $actorReference = $column === 'actor_id' || str_ends_with($column, '_actor_id');
                $polymorphicReference = str_ends_with($column, '_type')
                    && in_array(substr($column, 0, -5).'_id', $columns, true);
                if ($polymorphicReference || (($userReference || $actorReference)
                    && ! in_array($column, $foreignColumns, true))) {
                    $lockTables[] = $table;
                    break;
                }
            }
        }

        if ($lockTables === []) {
            return;
        }
        sort($lockTables, SORT_STRING);

        // NOWAIT fails closed on concurrent writers instead of holding a
        // global queue behind an administrative deletion. Locks are released
        // on commit/rollback. Names originate from the schema, not the request.
        $grammar = DB::connection()->getQueryGrammar();
        $qualified = array_map(fn (string $table): string => $grammar->wrapTable($schema.'.'.$table), $lockTables);
        try {
            DB::statement('LOCK TABLE '.implode(', ', $qualified).' IN SHARE ROW EXCLUSIVE MODE NOWAIT');
        } catch (QueryException $exception) {
            if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) === '55P03') {
                throw new UserCannotBeChangedException(
                    'Полное удаление недоступно: выполняется параллельное изменение связанных данных. Повторите операцию.',
                    409,
                );
            }
            throw $exception;
        }
    }

    /** @param array<string, list<int|string>> $plan */
    private function assertNoUnplannedRows(string $table, Builder $query, array $plan): void
    {
        if (($plan[$table] ?? []) !== []) {
            $query->whereNotIn('id', $plan[$table]);
        }
        if ($query->exists()) {
            throw new UserCannotBeChangedException('Полное удаление недоступно: связанные данные в '.$table.'.');
        }
    }

    /** @return list<int|string> */
    private function ids(Builder $query): array
    {
        return $query->orderBy('id')->lockForUpdate()->pluck('id')->all();
    }
}
