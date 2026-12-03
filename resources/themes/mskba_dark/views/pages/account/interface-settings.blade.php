@extends('theme::layouts.section-sidebar', [
    'title' => 'Интерфейс',
    'sectionId' => 'account',
    'sectionClass' => 'account-section',
    'contentTitle' => 'Интерфейс',
    'sidebarLabel' => 'Навигация аккаунта',
    'wrapSidebarPanel' => false,
    'sidebarPartial' => 'theme::partials.account.sidebar',
])

@section('section-content')
    <section class="account-settings-card">
        @if(session('status')) <p role="status">{{ session('status') }}</p> @endif
        <form method="POST" action="{{ route('account.settings.interface.update') }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="show_help_launcher" value="0">
            <label><input type="checkbox" name="show_help_launcher" value="1" @checked(old('show_help_launcher', $user->show_help_launcher ?? true))> Показывать кнопку помощи</label>
            <p class="text-muted">Настройка применяется в новом оформлении сайта.</p>
            @error('show_help_launcher') <p role="alert">{{ $message }}</p> @enderror
            <button type="submit" class="btn btn--primary">Сохранить</button>
        </form>
    </section>
@endsection
