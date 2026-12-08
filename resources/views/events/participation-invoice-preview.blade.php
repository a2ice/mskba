@extends('theme::layouts.app', ['title' => 'Предпросмотр счетов', 'breadcrumbs' => [
    ['label' => 'Мероприятия', 'url' => route('events.index')],
    ['label' => $event->title, 'url' => route('events.show', $event->routeIdentifier())],
    ['label' => 'Счета за участие', 'url' => route('events.participation-invoices.index', $event->routeIdentifier())],
    ['label' => 'Предпросмотр', 'url' => null],
]])
@section('content')
<section class="section app-invitation">
    <div class="container app-invitation__container participation-management invoice-management">
        <header class="participation-management__heading"><h1>Предпросмотр счетов</h1><p>{{ $event->title }}</p></header>
        @include('events.partials.invoice-batch-preview')
    </div>
</section>
@endsection
