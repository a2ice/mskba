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
                    <div class="venue-play-dialog__wall invitation-workspace__composer">
                        @include('components.chat-composer', [
                            'chatComposerId' => 'invitation-message-'.$selected->public_id,
                            'chatComposerActionUrl' => route('account.invitations.messages.store', $selected->public_id),
                            'chatComposerMaxLength' => 2000,
                            'chatComposerBody' => old('body', ''),
                            'chatComposerLabel' => 'Написать сообщение',
                            'primaryButton' => 'button primary',
                            'chatActions' => [],
                        ])
                    </div>
                    @include('components.event-discussion-styles')
                @else
                    <p>Отправка сообщений недоступна с учётом статуса приглашения и настроек приватности.</p>
                @endif
            </section>
        @endif
