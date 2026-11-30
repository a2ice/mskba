@extends('theme::layouts.account', ['title' => 'Мои контракты'])
@section('account-heading')
    @include('theme::pages.account.partials.section-heading', [
        'heading' => 'Мои контракты',
        'intro' => 'Все твои контракты, сгруппированные по типам и статусам.',
    ])
@endsection
@section('account-content')
    @include('account.partials.contracts-index', ['compactContractList' => true])
@endsection
