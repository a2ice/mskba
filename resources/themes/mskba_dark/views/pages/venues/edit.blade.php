@php
    $title = $venue?->name ?? 'Редактирование площадки';
    $breadcrumbs = $venue === null ? null : [
        ['label' => 'Аккаунт', 'url' => route('account')],
        ['label' => 'Мои контракты', 'url' => route('account.contracts')],
        ['label' => 'Мои площадки', 'url' => route('account.contracts.venues')],
        ['label' => $venue->name],
    ];
    $venueSidebarActive = 'edit';
    $hasPendingModeration = $venue?->moderationRequests
        ?->contains(fn ($request) => $request->status === \App\Modules\Moderation\Domain\Enums\ModerationRequestStatusEnum::PENDING) ?? false;
    $hasDraftRevision = ($venueRevision ?? null) !== null;
    $canSubmitModeration = $venue !== null && ! $hasPendingModeration && (
        $venue->status === \App\Modules\Venue\Domain\Enums\VenueStatusEnum::UNCONFIRMED
        || ($venue->status === \App\Modules\Venue\Domain\Enums\VenueStatusEnum::CONFIRMED && $hasDraftRevision)
    );
@endphp

@extends('theme::layouts.section-sidebar', [
    'title' => $title,
    'sectionId' => 'account',
    'sectionClass' => 'account-section',
    'contentTitle' => $title,
    'sidebarLabel' => 'Управление площадкой',
])

@section('section-sidebar')
    @if($venue !== null && ($tab ?? 'general') !== 'banner')
        @include('theme::partials.venues.internal-sidebar')
    @endif
@endsection

@section('section-content')
    @if(isset($error))
        <div class="alert alert-danger">
            {{ $error['message'] }}
        </div>
    @endif

    @if(session('error'))
        <div class="alert alert-danger">
            {{ session('error') }}
        </div>
    @endif

    @if(session('status'))
        <div class="alert alert-success">
            {{ session('status') }}
        </div>
    @endif

    @if($venue !== null && ($tab ?? 'general') === 'banner')
        @if($hasPendingModeration)
            <div class="alert alert-info" role="status">Изменения на модерации. После решения модератора редактирование снова станет доступно.</div>
        @elseif($editor['banner'] ?? false)
            @include('components.entity-banner-editor', [
                'model' => $venue,
                'context' => 'account',
                'bannerOverride' => app(\App\Modules\Media\Application\Services\VenueBannerDraftManager::class)->preview($venue),
            ])
        @endif
        <p>Изменения баннера опубликованной площадки проходят модерацию.</p>
        @if(!$hasPendingModeration && app(\App\Modules\Venue\Application\Services\VenueRevisionManager::class)->isBannerOnlyDraft($venue))
            <form method="POST" action="{{ route('account.venues.moderation.submit', $venue->routeIdentifier()) }}">
                @csrf
                <input type="hidden" name="editor_tab" value="banner">
                <button type="submit" class="btn btn--primary btn--sm">Отправить баннер на модерацию</button>
            </form>
        @endif
    @elseif($venue !== null)
        @if($ownershipDraft ?? null)
            <section class="section-card mb-4" aria-labelledby="venue-representative-heading">
                <h2 id="venue-representative-heading">Подтвердите управление площадкой</h2>
                <p>Черновик заявки сохранён. Документов: {{ $ownershipDraft->documents_count }}. Дополните заявку и отправьте её на проверку, когда будете готовы.</p>
                <a href="{{ route('account.venue-ownership.show', $ownershipDraft) }}" class="btn btn--secondary btn--sm">Продолжить заявку</a>
            </section>
        @endif
        @if($hasPendingModeration)
            <div class="alert alert-warning">
                Площадка находится на модерации. Данные ниже доступны для просмотра, но изменить их можно будет после решения модератора.
            </div>
        @elseif($canSubmitModeration)
            <section class="venue-edit-moderation-callout">
                <div>
                    <strong>{{ $venue->status === \App\Modules\Venue\Domain\Enums\VenueStatusEnum::CONFIRMED ? 'Изменения готовы к отправке' : 'Площадка готова к проверке' }}</strong>
                </div>
                <form method="POST" action="{{ route('account.venues.moderation.submit', $venue->routeIdentifier()) }}">
                    @csrf
                    <button type="submit" class="btn btn--primary btn--sm">
                        {{ $venue->status === \App\Modules\Venue\Domain\Enums\VenueStatusEnum::CONFIRMED ? 'Отправить изменения на модерацию' : 'Отправить на модерацию' }}
                    </button>
                </form>
            </section>
        @endif

        @include('theme::partials.venues.gallery-editor', [
            'venue' => $venue,
            'photos' => $venuePhotos ?? [],
            'readOnly' => $hasPendingModeration,
        ])

        @if(! $hasPendingModeration && app(\App\Modules\Venue\Application\Services\AccountVenueEditorAccess::class)->capabilities(auth()->user(), $venue)['banner'])
            <div class="mb-4">
                @include('components.entity-banner-editor', [
                    'model' => $venue,
                    'context' => 'account',
                    'bannerOverride' => $venue->status === \App\Modules\Venue\Domain\Enums\VenueStatusEnum::CONFIRMED
                        ? app(\App\Modules\Media\Application\Services\VenueBannerDraftManager::class)->preview($venue)
                        : $venue->banner,
                ])
            </div>
        @endif

        @include('theme::partials.venues.form', [
            'venue' => $venue,
            'types' => $types,
            'metros' => $metros,
            'action' => route('account.venues.update', $venue->routeIdentifier()),
            'method' => 'PUT',
            'cancelUrl' => route('account.contracts.venues'),
            'submitLabel' => 'Сохранить',
            'venueRevision' => $venueRevision ?? null,
            'readOnly' => $hasPendingModeration,
            'readOnlyMessage' => 'Дождитесь результата модерации — после этого редактирование снова станет доступно.',
        ])

        @include('theme::partials.venues.facilities-form', [
            'venue' => $venue,
            'venueRevision' => $venueRevision ?? null,
            'readOnly' => $hasPendingModeration,
        ])
    @endif
@endsection
