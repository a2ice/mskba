                @if(!$addressed)
                    <p>Для ответа войдите в аккаунт, которому адресовано приглашение. Можно открыть исходную ссылку в браузере и войти в нужный аккаунт.</p>
                @elseif($intent === null)
                    @unless($landingMode ?? false)
                    <form method="POST" action="{{ route('event-invitations.begin') }}">
                        @csrf
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                        <button class="button primary" name="decision" value="accept">{{ $event->hasEnded() ? 'Подтвердить участие' : 'Принять' }}</button>
                        @unless($event->hasEnded())<button class="button secondary" name="decision" value="interested">Подумаю</button>@endunless
                        <button class="button secondary" name="decision" value="decline">Отказаться</button>
                    </form>
                    @endunless
                @else
                    <p>Ваш выбор: {{ ['accept' => 'Принять', 'interested' => 'Подумаю', 'decline' => 'Отказаться'][$intent] }}.</p>
                    @unless($landingMode ?? false)
                    <form method="POST" action="{{ route('event-invitations.begin') }}">
                        @csrf
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                        <button class="button secondary" name="decision" value="accept">{{ $event->hasEnded() ? 'Подтвердить участие' : 'Принять' }}</button>
                        @unless($event->hasEnded())<button class="button secondary" name="decision" value="interested">Подумаю</button>@endunless
                        <button class="button secondary" name="decision" value="decline">Отказаться</button>
                    </form>
                    @endunless
                    @if(!$currentUser)
                        <p>Войдите или представьтесь, чтобы подтвердить свой выбор.</p>
                        <a class="button primary" href="{{ route('login', ['redirect_to' => route('event-invitations.continue')]) }}">Войти</a>
                        @if($telegramChoiceAvailable ?? false)
                            <form method="POST" action="{{ route('event-invitations.telegram') }}">
                                @csrf
                                <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                                <label class="check-label"><input type="checkbox" name="privacy_consent" value="1" required><span>Согласен с <a href="{{ route('privacy.policy') }}" target="_blank" rel="noopener noreferrer">обработкой персональных данных</a>.</span></label>
                                <button class="button primary">Продолжить через Telegram</button>
                            </form>
                        @elseif($invitation->recipient_user_id === null)
                        <h2>Давайте познакомимся</h2>
                        <form method="POST" action="{{ route('event-invitations.register') }}" class="app-invitation-form">
                            @csrf
                            <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                            <label class="field-group">Как вас зовут?<input name="first_name" value="{{ old('first_name') }}" maxlength="255" autocomplete="given-name" required></label>
                            <label class="field-group">Логин<input name="username" value="{{ old('username', $suggestedUsername) }}" minlength="3" maxlength="32" autocomplete="username" required></label>
                            <label class="field-group">Пароль<input name="password" type="password" autocomplete="new-password" required minlength="6"></label>
                            <label class="field-group">Повтор пароля<input name="password_confirmation" type="password" autocomplete="new-password" required></label>
                            <label class="check-label"><input type="checkbox" name="privacy_consent" value="1" required @checked(old('privacy_consent'))> Согласен с <a href="{{ route('privacy.policy') }}" target="_blank" rel="noopener noreferrer">обработкой персональных данных</a>.</label>
                            <button class="button primary">Создать аккаунт и продолжить</button>
                        </form>
                        @else<p>Войдите в аккаунт, для которого создано приглашение.</p>@endif
                    @elseif(!$ready)
                        <p>Завершите настройку аккаунта и подтвердите контакт. Приглашение пока не использовано.</p>
                        <form method="POST" action="{{ route('event-invitations.confirmation') }}">
                            @csrf
                            <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                            <button class="button primary">Продолжить</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('event-invitations.respond') }}">
                            @csrf
                            <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                            @if($intent === 'accept' && $costTerms)
                                <input type="hidden" name="cost_terms_version" value="{{ $costTerms['version'] }}">
                                <label class="check-label"><input type="checkbox" name="cost_acknowledged" value="1" required> Согласен со стоимостью {{ number_format($costTerms['amount_minor'] / 100, 2, ',', ' ') }} ₽. Это не оплата.</label>
                                @if($costTerms['comment'])<p>{{ $costTerms['comment'] }}</p>@endif
                            @endif
                            @if($intent === 'accept' && $trustRecording)
                                <label class="check-label"><input type="checkbox" name="trust_acknowledged" value="1" required> Согласен на взаимную доверенную связь после подтверждения участия, если она разрешена.</label>
                            @endif
                            @if($intent === 'decline')<label class="field-group">Причина отказа (необязательно)<textarea name="decline_reason" rows="3" maxlength="300">{{ old('decline_reason', $declineReason ?? '') }}</textarea></label>@endif
                            <label class="check-label"><input type="checkbox" name="confirm_decision" value="1" required> Подтверждаю свой выбор.</label>
                            <button class="button primary">Подтвердить</button>
                        </form>
                    @endif
                @endif
