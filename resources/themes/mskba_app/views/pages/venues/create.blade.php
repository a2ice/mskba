@extends('theme::layouts.app', [
    'title' => 'Добавить площадку',
    'breadcrumbs' => [
        ['label' => 'Площадки', 'url' => route('venues')],
        ['label' => 'Добавить площадку', 'url' => null],
    ],
])

@section('content')
    @include('theme::pages.venues.partials.creator-landing', ['types' => $types, 'metros' => $metros])
@endsection
