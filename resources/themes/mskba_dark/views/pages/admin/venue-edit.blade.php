@php $title = 'Редактирование площадки'; @endphp

@extends('theme::partials.admin.list-shell', [
    'title' => $title,
    'subtitle' => $venue->name.' · #'.$venue->id,
])

@section('section-content')
    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif

    <div class="admin-card">
        @if(auth('web')->user() && app(\App\Modules\Venue\Application\Services\BackofficeScheduleAccess::class)->allows(auth('web')->user(), $venue))
            <div class="mb-4"><a href="{{ \App\Filament\Backoffice\Resources\Venues\VenueResource::getUrl('schedule-studio', ['record' => $venue->id], panel: 'backoffice') }}" class="btn btn--secondary btn--sm">Расписание в Filament</a></div>
        @endif
        @include('theme::partials.venues.gallery-editor', [
            'venue' => $venue,
            'photos' => $venuePhotos ?? [],
            'adminMode' => true,
        ])

        @include('theme::partials.venues.form', [
            'venue' => $venue,
            'types' => $types,
            'metros' => $metros,
            'action' => route('admin.venues.update', $venue),
            'method' => 'PUT',
            'cancelUrl' => route('admin.venues'),
            'submitLabel' => 'Сохранить',
        ])

        @include('theme::partials.venues.facilities-form', [
            'venue' => $venue,
            'action' => route('admin.venues.update', $venue),
            'submitLabel' => 'Сохранить характеристики и удобства',
        ])
    </div>
@endsection
