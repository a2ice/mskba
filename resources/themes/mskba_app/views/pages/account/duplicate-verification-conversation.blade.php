@extends('theme::layouts.account', ['title' => 'Объединение аккаунтов №'.$thread->subject_id, 'compactSidebar' => true])

@section('account-content')
<div class="app-message-workspace">
    @include('theme::pages.account.partials.conversation-rail')
    <div class="app-messages" style="min-width:0">
        <h2>Объединение аккаунтов №{{ $thread->subject_id }}</h2>
        <x-duplicate-verification-chat :thread="$thread"/>
    </div>
</div>
@unless(app()->runningUnitTests())
    @vite('resources/js/duplicate-verification-chat.js')
@endunless
@endsection
