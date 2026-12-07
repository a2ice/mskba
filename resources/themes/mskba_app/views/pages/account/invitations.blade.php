@extends('theme::layouts.account', ['title' => 'Мои приглашения'])
@section('account-heading')
    @include('theme::pages.account.partials.section-heading', ['heading' => 'Мои приглашения'])
@endsection
@section('account-content')
    @include('account.partials.invitations-index')
@endsection
