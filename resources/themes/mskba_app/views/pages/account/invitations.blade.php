@extends(($eventInvitationLanding ?? false) ? 'theme::layouts.app' : 'theme::layouts.account', [
    'title' => ($eventInvitationLanding ?? false) ? 'Приглашение на мероприятие' : 'Мои приглашения',
    ...(($eventInvitationLanding ?? false) ? ['breadcrumbs' => [
        ['label' => 'Аккаунт', 'url' => route('account')],
        ['label' => 'Мои приглашения', 'url' => route('account.invitations')],
        ['label' => 'Приглашение', 'url' => null],
    ]] : []),
])
@if($eventInvitationLanding ?? false)
    @section('content')
        @include('account.partials.event-invitation-recipient')
    @endsection
@else
    @section('account-heading')
        @include('theme::pages.account.partials.section-heading', ['heading' => 'Мои приглашения'])
    @endsection
    @section('account-content')
        @include('account.partials.invitations-index')
    @endsection
@endif
