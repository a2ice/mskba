@extends('theme::layouts.section-sidebar', ['title'=>'Мои мероприятия','sectionId'=>'account','sectionClass'=>'account-section','contentTitle'=>'Мои мероприятия','sidebarLabel'=>'Навигация аккаунта','wrapSidebarPanel'=>false,'sidebarPartial'=>'theme::partials.account.sidebar'])
@section('section-content')
    <section class="section-card mb-4 d-flex align-items-center justify-content-between gap-3 flex-wrap">
        <p>Мероприятия, в которых ты участвуешь или которые организуешь.</p>
        <a class="btn btn--primary" href="{{ route('events.create') }}" data-quick-event-open>Создать мероприятие</a>
    </section>
    @include('components.account-my-events')
@endsection
