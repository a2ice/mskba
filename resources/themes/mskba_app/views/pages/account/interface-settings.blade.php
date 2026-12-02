@extends('theme::layouts.account', ['title' => 'Интерфейс'])

@section('account-heading')
    @include('theme::pages.account.partials.section-heading', ['heading' => 'Интерфейс'])
@endsection

@section('account-content')
    <section class="panel app-appearance-settings app-settings-panel">
        @if(session('status'))
            <p class="app-player-workspace__notice" role="status">{{ session('status') }}</p>
        @endif
        <form method="POST" action="{{ route('account.settings.interface.update') }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="show_help_launcher" value="0">
            <label>
                <input type="checkbox" name="show_help_launcher" value="1" @checked(old('show_help_launcher', $user->show_help_launcher ?? true))>
                Показывать кнопку помощи
            </label>
            <p class="muted">Быстрый доступ к FAQ и поддержке на страницах сайта.</p>
            @error('show_help_launcher') <p role="alert">{{ $message }}</p> @enderror
            <button type="submit" class="button primary">Сохранить</button>
        </form>
        <hr>
        <button type="button" class="button secondary" data-help-position-reset>Сбросить положение кнопки помощи</button>
        <p role="status" class="muted" data-help-position-status></p>
    </section>
@endsection
