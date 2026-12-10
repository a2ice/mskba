@props(['thread'])
<section class="panel" style="min-width:0;display:grid;gap:15px" data-duplicate-chat
         data-channel="duplicate-verification-threads.{{ $thread->id }}"
         data-state="{{ route('account.notifications.threads.duplicate-verification.state', $thread) }}"
         data-send="{{ route('account.notifications.threads.duplicate-verification.messages', $thread) }}"
         data-confirm="{{ route('account.notifications.threads.duplicate-verification.confirm', $thread) }}"
         data-read="{{ route('account.notifications.threads.duplicate-verification.read', $thread) }}"
         data-csrf="{{ csrf_token() }}">
    <div>
        <h3>{{ $thread->type === 'duplicate_primary' ? 'Основной аккаунт' : 'Присоединяемый аккаунт' }}</h3>
        <p data-duplicate-status role="status">Загрузка обсуждения…</p>
    </div>
    <div data-duplicate-history role="log" tabindex="0" style="max-height:420px;overflow:auto;display:grid;gap:12px"></div>
    <div data-duplicate-code hidden>
        <p>Код подтверждения (виден только тебе):</p>
        <strong data-duplicate-secret style="font-size:1.5rem;letter-spacing:.15em"></strong>
    </div>
    <form data-duplicate-confirm hidden>
        <label>Код из второго аккаунта
            <input name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="off" required>
        </label>
        <button class="button primary" type="submit">Подтвердить код</button>
    </form>
    <form data-duplicate-send hidden>
        <textarea name="body" aria-label="Новое сообщение" placeholder="Написать сообщение…" maxlength="2000" rows="3" required></textarea>
        <button class="button primary" type="submit">Отправить</button>
    </form>
    <p data-duplicate-error role="alert" hidden></p>
</section>
