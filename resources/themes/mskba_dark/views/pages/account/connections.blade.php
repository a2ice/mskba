@extends('theme::layouts.section-sidebar', [
    'title' => 'Мои связи', 'sectionId' => 'account', 'sectionClass' => 'account-section',
    'contentTitle' => 'Мои связи', 'sidebarLabel' => 'Навигация аккаунта',
    'wrapSidebarPanel' => false, 'sidebarPartial' => 'theme::partials.account.sidebar',
])
@section('section-content')
    @include('account.partials.connections-index')
@endsection
