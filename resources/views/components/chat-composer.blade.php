{{-- Shared composer: callers supply permitted actions as id/value/label/optional slot.
     Action handlers belong to the caller; server permissions are still authoritative. --}}
@php
    $postAction = $chatComposerActionUrl ?? null;
    $maxLength = $chatComposerMaxLength ?? 200;
    $initialBody = $chatComposerBody ?? '';
@endphp
<form data-chat-composer @if($postAction) data-chat-native-post data-chat-can-post="true" method="POST" action="{{ $postAction }}" @else data-venue-play-message-form data-chat-can-post="false" hidden @endif>
    @if($postAction)
        @csrf
    @endif
    <div class="chat-composer__surface">
    <textarea data-message-submit-shortcut id="{{ $chatComposerId }}" name="body" maxlength="{{ $maxLength }}" rows="2" required
        aria-label="{{ $chatComposerLabel ?? 'Написать сообщение' }}" placeholder="{{ $chatComposerLabel ?? 'Написать сообщение' }}">{{ $initialBody }}</textarea>
    <div class="venue-play-dialog__message-footer">
        <small data-venue-play-chars aria-label="Осталось символов">{{ max(0, $maxLength - strlen(mb_convert_encoding($initialBody, 'UTF-16LE', 'UTF-8')) / 2) }}</small>
        @unless($postAction)
        <details class="chat-actions" data-chat-actions>
            <summary class="chat-actions__toggle" aria-label="Действия с сообщением" title="Действия с сообщением" aria-disabled="true"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg></summary>
            <div class="chat-actions__menu" role="group" aria-label="Действия с сообщением">
                <button type="button" data-venue-play-edit-cancel data-chat-action="cancel-edit" hidden>Отменить</button>
                @foreach($chatActions ?? [] as $action)
                    <button type="button" data-chat-action="{{ $action['id'] }}"
                        data-chat-action-value="{{ $action['value'] ?? '' }}"
                        @if(isset($action['slot'])) data-chat-action-slot="{{ $action['slot'] }}" @endif>{{ $action['label'] }}</button>
                @endforeach
                <button type="button" class="chat-actions__danger" data-venue-play-delete data-chat-context-delete hidden>Удалить</button>
            </div>
        </details>
        @endunless
        <button type="submit" class="{{ $primaryButton }} venue-play-dialog__send" aria-label="Отправить сообщение" title="Отправить сообщение">
            <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 12h15m-6-6 6 6-6 6"/></svg>
        </button>
    </div>
    </div>
    @include('components.message-submit-hint')
</form>
