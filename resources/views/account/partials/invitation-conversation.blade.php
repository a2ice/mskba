@if($dialogVisible)
            <section class="account-contracts-workspace__card invitation-workspace__conversation" id="invitation-private-discussion">
                <h2>Обсуждение приглашения</h2>
                <p>Личный диалог отправителя и получателя. Сообщения не публикуются в чате мероприятия.</p>
                @forelse($dialogMessages as $message)
                    <article class="invitation-workspace__message">
                        <p><strong>{{ in_array((int) $message->sender_user_id, $dialogViewerIds, true) ? 'Вы' : 'Собеседник' }}</strong> · {{ $message->created_at->format('d.m.Y H:i') }}</p>
                        <p style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $message->body }}</p>
                    </article>
                @empty
                    <p>Сообщений пока нет.</p>
                @endforelse
                @if($dialogWritable)
                    <form method="POST" action="{{ route('account.invitations.messages.store', $selected->public_id) }}">
                        @csrf
                        <label class="field-group">Сообщение<textarea data-message-submit-shortcut name="body" required maxlength="2000" rows="3">{{ old('body') }}</textarea>
    @include('components.message-submit-hint')</label>
                        <button class="account-contracts-workspace__primary" type="submit">Отправить</button>
                    </form>
                @else
                    <p>Отправка сообщений недоступна с учётом статуса приглашения и настроек приватности.</p>
                @endif
            </section>
        @endif
