<div class="event-invite-link-actions">
    @if($recordUrl)
        <button class="button secondary" type="button" data-invite-copy-url="{{ $recordUrl }}">Копировать</button>
        <button class="button secondary" type="button" data-invite-show-qr aria-expanded="false">QR-код</button>
    @else
        <span class="muted">Старая ссылка: исходный ключ не сохранён.</span>
    @endif
    <form method="POST" action="{{ route('events.participation-invitations.links.revoke', [$event->routeIdentifier(),$recordKind,$recordId]) }}" data-invite-revoke>
        @csrf
        <button class="button secondary" type="submit">Отозвать</button>
    </form>
</div>
@if($recordUrl)
    <div class="event-invite-record-qr" data-invite-link-result hidden>
        <canvas data-invite-qr width="256" height="256" role="img" aria-label="QR-код приглашения"></canvas>
        <label class="field-group"><span>Ссылка</span><input data-invite-result-url readonly value="{{ $recordUrl }}"></label>
    </div>
@endif
<p class="muted" data-invite-copy-status role="status"></p>
