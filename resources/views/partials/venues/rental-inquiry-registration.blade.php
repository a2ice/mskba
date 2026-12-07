<section class="container app-rental-pricing">
    <h1>Представьтесь, чтобы отправить вопрос</h1>
    <p>{{ $venue->name }} · {{ $payload['duration_minutes'] }} мин.</p>
    @if($payload['note'])<p><strong>Ваш вопрос:</strong> {{ $payload['note'] }}</p>@endif
    @if(session('error'))<p role="alert">{{ session('error') }}</p>@endif
    @if($errors->any())
        <div role="alert">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif
    <form method="POST" action="{{ route('venues.pre-requests.registration.store', [$venue->id, $token]) }}">
        @csrf
        <label class="field-group form-label d-block">Как вас зовут?
            <input class="form-control" name="first_name" value="{{ old('first_name') }}" autocomplete="given-name" maxlength="255" required>
        </label>
        <label class="field-group form-label d-block">Email для ответа
            <input class="form-control" type="email" name="email" value="{{ old('email') }}" autocomplete="email" maxlength="255" required>
        </label>
        <label class="field-group form-label d-block">Пароль для дальнейшего входа
            <input class="form-control" type="password" name="password" autocomplete="new-password" minlength="6" maxlength="255" required>
        </label>
        <label class="field-group form-label d-block">Повторите пароль
            <input class="form-control" type="password" name="password_confirmation" autocomplete="new-password" minlength="6" maxlength="255" required>
        </label>
        <p>Пароль должен содержать заглавную и строчную латинские буквы, цифру и специальный символ.</p>
        <label class="form-label d-block">
            <input type="checkbox" name="privacy_consent" value="1" required @checked(old('privacy_consent'))>
            Я даю согласие на обработку персональных данных (<a href="{{ route('privacy.policy') }}" target="_blank" rel="noopener noreferrer">документы</a>).
        </label>
        <label class="form-label d-block">
            <input type="checkbox" name="private_profile" value="1" required @checked(old('private_profile'))>
            Создать закрытый профиль. Настройки публичности можно изменить позднее.
        </label>
        <button type="submit" class="button primary btn btn--primary">Продолжить к подтверждению email</button>
    </form>
    <p><a href="{{ route('login') }}">У меня уже есть аккаунт — войти</a></p>
    <small>Заполнять полный профиль не нужно. После подтверждения email отправим сохранённый вопрос. Время не резервируется.</small>
</section>
