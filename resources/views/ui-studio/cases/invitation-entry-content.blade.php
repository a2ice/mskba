{{-- Candidate presentation: semantic state, data and actions are separate from the preview adapter. --}}
<main class="container invitation-candidate" data-invitation-candidate data-initial-state="{{ $initialState }}"
    data-supports-maybe="{{ $fixture['supports_maybe'] ? '1' : '0' }}">
    <h1 tabindex="-1" data-invitation-heading>Вы получили приглашение</h1>
    <section class="panel invitation-candidate__panel" aria-labelledby="invitation-context-title">
        <div class="invitation-candidate__context">
            <p class="muted">{{ $fixture['sender'] }} приглашает вас на мероприятие</p>
            <h2 id="invitation-context-title">{{ $fixture['title'] }}</h2>
            <p class="meta">{{ $fixture['date'] }}</p>
            <p class="meta">{{ $fixture['venue'] }}</p>
            <details class="invitation-candidate__details">
                <summary>Подробнее</summary>
                <p>{{ $fixture['description'] }}</p>
            </details>
        </div>

        <div data-invitation-state="entry">
            @if($fixture['creates_mutual_trust'])
                <p class="muted">После подтверждённого участия по этому приглашению вы и организатор будете добавлены в доверенные списки друг друга.</p>
            @endif
            <div class="actions invitation-candidate__actions" aria-label="Ответ на приглашение">
                <button type="button" class="button primary" data-invitation-intent="accept">Принять</button>
                <button type="button" class="button secondary" data-invitation-intent="decline">Отказаться</button>
                @if($fixture['supports_maybe'])
                    <button type="button" class="button ghost" data-invitation-intent="maybe">Подумаю</button>
                @endif
            </div>
        </div>

        <div data-invitation-state="account" hidden>
            <h2 tabindex="-1">У вас уже есть аккаунт на MSKBA?</h2>
            <p class="muted">Ваш ответ сохранён до завершения входа.</p>
            <div class="actions invitation-candidate__actions">
                <button type="button" class="button primary" data-invitation-next="existing">Да, войти</button>
                <button type="button" class="button secondary" data-invitation-next="new">Нет, создать аккаунт</button>
            </div>
            <button type="button" class="button ghost" data-invitation-next="normal">Назад</button>
        </div>

        <div data-invitation-state="existing" hidden>
            <h2 tabindex="-1">Вход в аккаунт</h2>
            <p class="muted">В рабочем сценарии здесь используется существующая авторизация MSKBA. После входа выбранное действие возобновляется автоматически.</p>
            <button type="button" class="button primary" data-invitation-demo-auth>Смоделировать успешный вход</button>
            <button type="button" class="button ghost" data-invitation-next="account">Назад</button>
        </div>

        <div data-invitation-state="new" hidden>
            <h2 tabindex="-1">Давайте познакомимся</h2>
            <fieldset data-invitation-demo-registration class="invitation-candidate__form">
                <div class="field-group">
                    <label for="invitation-fixture-name">Как к вам обращаться?</label>
                    <input id="invitation-fixture-name" type="text" maxlength="80" autocomplete="off" required>
                </div>
                <label class="check-label">
                    <input type="checkbox" required>
                    <span>Согласен на обработку персональных данных (демонстрация)</span>
                </label>
                <button type="button" class="button primary" data-invitation-demo-register>Продолжить</button>
            </fieldset>
            <button type="button" class="button ghost" data-invitation-next="account">Назад</button>
        </div>

        <div data-invitation-state="loading" role="status" aria-busy="true" hidden>
            <p>Проверяем приглашение и возможность выполнить действие…</p>
            <button type="button" class="button primary" disabled>Выполняется…</button>
        </div>

        @foreach([
            'accepted' => ['Вы успешно присоединились к мероприятию', 'Участие подтверждено.', 'success'],
            'declined' => ['Вы отклонили приглашение', 'Ваш отказ сохранён.', null],
            'maybe' => ['Ваш ответ «Подумаю» сохранён', 'Участие пока не подтверждено.', null],
            'pending' => ['Ответ принят', 'Участие ожидает подтверждения организатором.', null],
            'expired' => ['Срок действия приглашения истёк', 'Обратитесь к отправителю за новым приглашением.', null],
            'error' => ['Не удалось выполнить действие', 'На мероприятие больше нет свободных мест. Участие не подтверждено.', 'error'],
        ] as $resultState => [$heading, $description, $tone])
            <div data-invitation-state="{{ $resultState }}" @if($tone) data-result-tone="{{ $tone }}" @endif hidden>
                <h2 tabindex="-1" data-invitation-result-heading>{{ $heading }}</h2>
                <p @if($resultState === 'error') role="alert" @else role="status" @endif>{{ $description }}</p>
                @if($resultState === 'accepted')
                    <button type="button" class="button primary" data-invitation-preview-action="Открытие мероприятия">Перейти к мероприятию</button>
                @endif
                <button type="button" class="button ghost" data-invitation-next="guest">К началу демо</button>
            </div>
        @endforeach
        <p data-invitation-preview-note class="muted" role="status" hidden></p>
    </section>

    <section class="panel invitation-candidate__panel" data-invitation-first-steps aria-labelledby="invitation-first-steps-title" hidden>
        <h2 id="invitation-first-steps-title">Первые шаги на MSKBA</h2>
        <div class="actions invitation-candidate__actions">
            <button type="button" class="button secondary" data-invitation-preview-action="Игровые характеристики">Игровые характеристики</button>
            <button type="button" class="button secondary" data-invitation-preview-action="Площадки">Площадки</button>
            <button type="button" class="button secondary" data-invitation-preview-action="Интересы">Интересы</button>
        </div>
    </section>
</main>
