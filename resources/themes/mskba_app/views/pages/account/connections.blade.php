@extends('theme::layouts.account', ['title' => 'Мои связи'])
@section('account-heading')
    @include('theme::pages.account.partials.section-heading', ['heading' => 'Мои связи'])
@endsection
@section('account-content')
    @include('account.partials.connections-index')
@endsection
