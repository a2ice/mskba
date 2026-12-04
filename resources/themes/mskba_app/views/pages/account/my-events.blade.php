@extends('theme::layouts.account', ['title' => 'Мои мероприятия'])
@section('account-heading')
    @include('theme::pages.account.partials.section-heading', ['heading' => 'Мои мероприятия'])
    @push('account-intro')
        <section class="panel app-account-intro app-account-intro--with-action" aria-label="О разделе">
            <p>Мероприятия, в которых ты участвуешь или которые организуешь.</p>
            <a class="button primary app-account-intro__action" href="{{ route('events.create') }}" data-quick-event-open>Создать мероприятие</a>
        </section>
    @endpush
@endsection
@section('account-content')
    @include('components.account-my-events')
@endsection
