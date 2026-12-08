@extends('theme::layouts.app', ['title' => 'Предпросмотр счетов', 'breadcrumbs' => [
    ['label' => 'Мероприятия', 'url' => route('events.index')],
    ['label' => 'Счета за участие', 'url' => route('events.participation-invoices.index', $event->routeIdentifier())],
    ['label' => 'Предпросмотр', 'url' => null],
]])
@section('content')
<section class="section app-invitation">
    <div class="container app-invitation__container">
        <h1>{{ $event->title }}</h1>
        @include('events.partials.invoice-batch-preview')
    </div>
</section>
@endsection
