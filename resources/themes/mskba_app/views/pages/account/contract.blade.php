@extends('theme::layouts.account', ['title' => 'Контракт'])
@section('account-heading')
    @include('theme::pages.account.partials.section-heading', [
        'heading' => 'Контракт',
        'intro' => ($contract ?? null)?->name,
    ])
@endsection
@section('account-content')
    @if(isset($error))
        <p role="alert">{{ $error['message'] }}</p>
    @elseif($contract && isset($model))
        <div class="account-contracts-workspace">
            <article class="account-contracts-workspace__card">
                <h2>{{ $contract->scopes[0]['name'] ?? $contract->name ?? 'Контракт' }}</h2>
                <dl class="details-list">
                    <div><dt>Номер</dt><dd>{{ $contract->number ?? $contract->id }}</dd></div>
                    <div><dt>Тип</dt><dd>{{ $model->membership?->scope_type?->value === 'event' ? 'Мероприятие' : ($model->membership?->scope_type?->label() ?? $contract->type) }}</dd></div>
                    <div><dt>Статус</dt><dd>{{ $contract->status }}</dd></div>
                    <div><dt>Роль</dt><dd>{{ $contract->accessLevelLabel ?? '—' }}</dd></div>
                    <div><dt>Права</dt><dd>{{ $contract->permissions ?: '—' }}</dd></div>
                    <div><dt>Назначен</dt><dd>{{ $contract->assignedByUser?->name ?? $contract->assignedBy ?? '—' }}</dd></div>
                    <div><dt>Действует с</dt><dd>{{ $contract->startsAt ?? 'даты назначения' }}</dd></div>
                    <div><dt>Срок</dt><dd>{{ $contract->expiresAt ?? 'Бессрочно' }}</dd></div>
                </dl>
                @if(filled($contract->description) && $contract->description !== \App\Modules\Contract\Application\Services\EntityContractManager::COMMENT_MARKER)
                    <p>{{ $contract->description }}</p>
                @endif
                @include('account.partials.contract-revision')
                @if($canRespond)
                    <p>Ожидает вашего ответа</p>
                    <div class="account-contracts-workspace__actions">
                        @foreach(['accept' => 'Принять', 'decline' => 'Отклонить'] as $decision => $label)
                            <form method="POST" action="{{ route('account.contracts.respond', $model->membership->id) }}">
                                @csrf<input type="hidden" name="decision" value="{{ $decision }}">
                                <button type="submit" class="account-contracts-workspace__secondary">{{ $label }}</button>
                            </form>
                        @endforeach
                    </div>
                @endif
                @if($model->verification_requirement === 'required')
                    <p>Подтверждение: <strong>{{ match($model->verification?->status) { 'verified' => 'Проверено', 'rejected' => 'Отклонено', default => 'Ожидает проверки' } }}</strong></p>
                    @foreach($model->evidenceDocuments as $document)
                        <a href="{{ route('account.contract-evidence.download', [$model->id, $document->id]) }}">{{ $document->name }}</a>
                    @endforeach
                    @if($model->status === \App\Modules\Contract\Domain\Enums\ContractStatusEnum::ACTIVE)
                        <form method="POST" enctype="multipart/form-data" action="{{ route('account.contract-evidence.store', $model->id) }}">
                            @csrf
                            <label class="field-group">Подтверждающий документ (PDF или изображение, до 10 МБ)
                                <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.webp" required>
                            </label>
                            <button type="submit" class="button secondary">Отправить на проверку</button>
                        </form>
                    @endif
                @endif
                <div class="account-contracts-workspace__actions">
                    @if($canManage)
                        <a class="account-contracts-workspace__secondary" href="{{ route('account.contracts.manage', $model->membership->id) }}">Управлять контрактами</a>
                    @endif
                    @if($venue)
                        <a class="account-contracts-workspace__secondary" href="{{ route('account.venue-contracts.show', $venue->id) }}">Полномочия и заявки площадки</a>
                        @if($venueEditUrl)<a class="account-contracts-workspace__secondary" href="{{ $venueEditUrl }}">Редактировать площадку</a>@endif
                        @if($venueAccess?->canEditSchedule)<a class="account-contracts-workspace__secondary" href="{{ route('account.venues.schedule.edit', $venue->routeIdentifier()) }}">Расписание</a>@endif
                        @if($canManageOffers)<a class="account-contracts-workspace__secondary" href="{{ route('account.venues.group-offers.index', ['venue' => $venue->id]) }}">Промокоды</a>@endif
                        @if($venueAccess?->canDecideBookingRequests)<a class="account-contracts-workspace__secondary" href="{{ route('account.venue-bookings.inbox', ['venue_id' => $venue->id]) }}">Заявки на аренду</a>@endif
                    @endif
                    @foreach($contract->scopes as $scope)
                        @if($scope['url'])<a class="account-contracts-workspace__secondary" href="{{ $scope['url'] }}">Посмотреть {{ $scope['type_label'] }}</a>@endif
                    @endforeach
                </div>
            </article>
            <a href="{{ route('account.contracts') }}">К списку контрактов</a>
        </div>
    @endif
@endsection
