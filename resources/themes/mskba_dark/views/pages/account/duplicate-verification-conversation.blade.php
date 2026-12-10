@extends('theme::layouts.section-sidebar', [
    'title' => 'Объединение аккаунтов №'.$thread->subject_id,
    'sectionId' => 'account', 'sectionClass' => 'account-section',
    'contentTitle' => 'Объединение аккаунтов №'.$thread->subject_id,
    'sidebarLabel' => 'Навигация аккаунта', 'wrapSidebarPanel' => false,
    'sidebarPartial' => 'theme::partials.account.sidebar',
])

@section('section-content')
<a href="{{ route('account.notifications') }}">Все сообщения</a>
<x-duplicate-verification-chat :thread="$thread"/>
@unless(app()->runningUnitTests())
    @vite('resources/js/duplicate-verification-chat.js')
@endunless
@endsection
