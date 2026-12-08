@extends('theme::layouts.app', ['title' => 'Расписание аренды · '.$venue->name])

@section('content')
<section class="container">
    <header class="app-account-overview__intro">
        <h1>Расписание аренды</h1>
        <p>{{ $venue->name }} · заявки и уточнения по доступным вам залам.</p>
        <a class="button secondary" href="{{ route('account.venue-bookings.inbox') }}">Входящие заявки</a>
    </header>
    @include('theme::pages.venues.partials.management-schedule-studio')
</section>
@endsection
