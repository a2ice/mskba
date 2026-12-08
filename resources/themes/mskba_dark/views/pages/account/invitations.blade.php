@extends('theme::layouts.section-sidebar', [
    'title' => 'Мои приглашения', 'sectionId' => 'account', 'sectionClass' => 'account-section',
    'contentTitle' => 'Мои приглашения', 'sidebarLabel' => 'Навигация аккаунта',
    'wrapSidebarPanel' => false, 'sidebarPartial' => 'theme::partials.account.sidebar',
])
@section('section-content')
    @include('account.partials.invitations-index')
@endsection
