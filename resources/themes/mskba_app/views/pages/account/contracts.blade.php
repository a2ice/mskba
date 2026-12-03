@extends('theme::layouts.account', ['title' => 'Мои контракты'])
@section('account-heading')
    @include('theme::pages.account.partials.section-heading', [
        'heading' => 'Мои контракты',
        'intro' => 'Ваши контракты и заявки на подтверждение полномочий.',
    ])
@endsection
@section('account-content')
    @include('theme::pages.account.partials.unified-contracts')
@endsection
