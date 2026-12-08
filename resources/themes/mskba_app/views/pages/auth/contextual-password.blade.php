@extends('theme::layouts.app', ['title' => 'Установить пароль', 'breadcrumbs' => []])
@section('content')
<section class="container app-account-section__inner" style="padding-block:24px;max-width:540px">
    <article class="panel" style="padding:20px">
        <h1>Установить пароль</h1>
        <p>Твой логин: {{ $login }}</p>
        @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        <form method="POST" action="{{ $formUrl }}">
            @csrf
            <label class="field-group form-label d-block">Новый пароль
                <input class="form-control" name="password" type="password" minlength="6" maxlength="255" required autocomplete="new-password">
            </label>
            <label class="field-group form-label d-block">Повтори пароль
                <input class="form-control" name="password_confirmation" type="password" minlength="6" maxlength="255" required autocomplete="new-password">
            </label>
            <p>Не менее 6 символов, заглавная и строчная латинская буква, цифра и специальный символ.</p>
            <button type="submit" class="button primary">Установить пароль</button>
        </form>
    </article>
</section>
@endsection
