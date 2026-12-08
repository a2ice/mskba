@if(isset($model, $effectiveRevision))
    <section class="account-contracts-workspace__card" aria-label="Редакции контракта">
        <h3>Редакции контракта</h3>
        <p>Текущая редакция: <strong>{{ $effectiveRevision }}</strong></p>
        @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
        @if($pendingRevision ?? null)
            @php
                $proposal = $pendingRevision->snapshot;
                $baseline = $pendingRevision->base_snapshot;
                $scope = $model->membership?->scope_type;
                $options = $scope === null ? [] : app(\App\Modules\Contract\Application\Services\BackofficeContractEditor::class)->contextualPermissionOptions($model);
            @endphp
            <h4>Редакция {{ $pendingRevision->version }} — ожидает принятия</h4>
            <p>До принятия новые разрешения не действуют. Уже отозванные полномочия не восстанавливаются.</p>
            <dl class="details-list">
                <div><dt>Название</dt><dd>{{ $proposal['name'] }}</dd></div>
                <div><dt>Роль</dt><dd>{{ $proposal['role'] }}</dd></div>
                <div><dt>Срок новой редакции</dt><dd>{{ $proposal['expires_at'] ? \Carbon\Carbon::parse($proposal['expires_at'])->format('d.m.Y H:i') : 'Бессрочно' }}</dd></div>
                <div><dt>Предлагаемые полномочия</dt><dd>
                    <ul>
                        @forelse($proposal['permissions'] as $permission)
                            <li>{{ $options[$permission] ?? $permission }}@if(!in_array($permission, $baseline['permissions'], true)) — новое@endif</li>
                        @empty
                            <li>Нет полномочий</li>
                        @endforelse
                    </ul>
                </dd></div>
                @if(filled($proposal['notes']))<div><dt>Условия</dt><dd>{{ $proposal['notes'] }}</dd></div>@endif
            </dl>
            @if($model->verification_requirement === 'required')
                <p>После принятия новой редакции потребуется повторная проверка условий.</p>
            @endif
            @if($canRespondRevision ?? false)
                <div class="account-contracts-workspace__actions">
                    @foreach(['accept' => 'Принять новую редакцию', 'decline' => 'Отклонить новую редакцию'] as $decision => $label)
                        <form method="POST" action="{{ route('account.contracts.revisions.respond', [$model->id, $pendingRevision->id]) }}">
                            @csrf<input type="hidden" name="decision" value="{{ $decision }}">
                            <button type="submit" class="account-contracts-workspace__secondary btn btn-outline-secondary">{{ $label }}</button>
                        </form>
                    @endforeach
                </div>
            @else
                <p>Условия изменились. Эта редакция больше недоступна для принятия.</p>
            @endif
        @endif
        @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
    </section>
@endif
