<div class="participation-management__issued event-invite-link-result" data-invite-link-result @if(empty($resultUrl)) hidden @endif>
    <strong data-invite-result-title>{{ ($resultType ?? '') === 'shared' ? 'Общая ссылка создана' : 'Индивидуальная ссылка создана' }}</strong>
    <canvas data-invite-qr width="256" height="256" role="img" aria-label="QR-код приглашения"></canvas>
    <label class="field-group"><span>Ссылка на приглашение</span><input data-invite-result-url readonly value="{{ $resultUrl ?? '' }}" aria-label="Ссылка на приглашение"></label>
    <div class="event-invite-link-actions">
        <button class="button secondary" type="button" data-invite-copy>Копировать</button>
        <button class="button secondary" type="button" data-invite-share hidden>Поделиться</button>
    </div>
    <p class="muted" data-invite-result-status role="status"></p>
    @if(!empty($resultWorkspace))<a class="button secondary" href="{{ $resultWorkspace }}">Все ссылки и приглашения</a>@endif
    @if(!empty($telegramLink))<label class="field-group"><span>Ссылка для Telegram Mini App</span><input readonly value="{{ $telegramLink }}" onclick="this.select()"></label>@endif
</div>
