<section class="panel app-profile__panel" aria-labelledby="app-profile-address-heading">
    <h2 id="app-profile-address-heading">Никнейм и ссылка на профиль</h2>
    <form method="POST" action="{{ route('account.nickname.update') }}"
          class="app-profile__nickname-form field-group" data-profile-nickname-form>
        @csrf
        @method('PATCH')
        <label for="app-profile-nickname">Публичный никнейм</label>
        <div class="app-profile__nickname-line">
            <input id="app-profile-nickname" name="nickname" type="text"
                   value="{{ $user->nickname }}" maxlength="30" minlength="3"
                   pattern="[a-zA-Z][a-zA-Z0-9_]{2,29}" autocomplete="off"
                   spellcheck="false" placeholder="{{ $nicknameSuggestion }}"
                   aria-describedby="app-profile-nickname-help app-profile-nickname-feedback">
            <button type="submit" class="button secondary">Сохранить</button>
        </div>
        <small id="app-profile-nickname-help">Никнейм может использоваться в ссылке на твою публичную страницу. От 3 до 30 символов: первая — латинская буква, далее буквы, цифры и _. Никнейм должен быть свободен.</small>
        <span id="app-profile-nickname-feedback" role="status" aria-live="polite"
              data-profile-nickname-feedback></span>
    </form>
    <div class="app-profile__public-url">
        <span>Ссылка на профиль</span>
        <a href="{{ $publicProfileUrl }}" data-profile-public-url>{{ $publicProfileUrl }}</a>
    </div>
</section>
