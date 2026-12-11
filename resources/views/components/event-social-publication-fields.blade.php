@php
    $socialEvent = $socialEvent ?? null;
    $socialChats = app(\App\Modules\Telegram\Application\Services\TelegramChatRegistry::class)->activeEventChats();
    $socialPublications = $socialEvent?->telegramPublications()->with('polls')->get()->keyBy(fn ($publication) => (string) $publication->chat_id) ?? collect();
    $existingSocialChats = $socialPublications->keys()->map('strval')->all();
    $standalonePublications = $standalonePublications ?? false;
    $manageSocial = $standalonePublications || $socialEvent?->status === \App\Modules\Event\Domain\Enums\EventStatusEnum::PUBLISHED;
    $canPublishNew = !$standalonePublications || ($socialEvent->status === \App\Modules\Event\Domain\Enums\EventStatusEnum::PUBLISHED && $socialEvent->visibility === \App\Modules\Event\Domain\Enums\EventVisibilityEnum::PUBLIC && $socialEvent->starts_at?->isFuture() && !$socialEvent->isClosed());
    $actionLabels = ['refresh' => 'Обновить публикацию', 'republish' => 'Опубликовать повторно',
        'add_poll' => 'Добавить голосование', 'restart_poll' => 'Перезапустить голосование', 'delete' => 'Удалить публикацию'];
    $availableSocialChats = $socialChats->reject(fn ($chat) => in_array((string) $chat->telegram_chat_id, $existingSocialChats, true));
    $draftSocialChats = $socialEvent?->isPreparationDraft() ? ($socialEvent->draft_telegram_chat_ids ?? []) : [];
    $chosenSocialChats = array_map('strval', (array) old('telegram_chat_ids', $draftSocialChats));
    $socialSelected = old('publish_to_telegram', $draftSocialChats !== []);
@endphp
@if($socialChats->isNotEmpty())
    <details class="event-social-publication mb-3" @if($standalonePublications || $socialSelected || $existingSocialChats !== []) open @endif>
        <summary>Публикация в соцсетях</summary>
        <div class="mt-2">
            <details @if($standalonePublications || $socialSelected || $existingSocialChats !== []) open @endif>
                <summary>Telegram</summary>
                @foreach($socialChats as $socialChat)
                    @if(in_array((string) $socialChat->telegram_chat_id, $existingSocialChats, true))
                        @php
                            $publication = $socialPublications->get((string) $socialChat->telegram_chat_id);
                            $poll = $publication->polls->sortByDesc('generation')->first();
                            $publicationStatus = match($publication->status) {
                                'published' => 'Опубликовано', 'removed' => 'Удалено', 'failed' => 'Ошибка отправки',
                                'closed' => 'Закрыто', default => 'Ожидает публикации',
                            };
                            $pollStatus = $publication->mode->value !== 'card_with_poll' ? 'Без опроса' : match($poll?->status) {
                                'open' => 'Опрос открыт', 'closed' => 'Опрос закрыт', 'closing' => 'Закрытие опроса',
                                'failed', 'unknown' => 'Ошибка опроса', default => 'Опрос ожидает отправки',
                            };
                            $unknownSend = ($publication->message_id === null && $publication->send_started_at !== null)
                                || ($poll && $poll->message_id === null && $poll->send_started_at !== null);
                            $actions = $publication->status === 'removed' ? ['republish'] : ['refresh', 'republish', 'delete'];
                            if ($publication->status !== 'removed' && $publication->message_id !== null) {
                                if ($publication->mode->value === 'card') $actions[] = 'add_poll';
                                elseif ($poll?->message_id !== null) $actions[] = 'restart_poll';
                            }
                            if (!$canPublishNew) $actions = array_values(array_intersect($actions, ['delete']));
                            if ($publication->pending_action !== null) $actions = [$publication->pending_action];
                        @endphp
                        <div class="field-group">
                            <label for="telegram-action-{{ $publication->id }}">{{ $socialChat->title }} — {{ $publicationStatus }}</label>
                            <small>{{ $pollStatus }}</small>
                            @if($publication->pending_action)
                                <small>{{ $actionLabels[$publication->pending_action] ?? 'Действие' }}: {{ $publication->last_error ? 'требует повтора' : 'в очереди' }}</small>
                            @endif
                            @if($publication->last_error || $poll?->last_error)
                                <small role="alert">Telegram не подтвердил операцию. {{ $unknownSend ? 'Требуется проверка администратором.' : 'Можно повторить действие.' }}</small>
                            @endif
                            @if($manageSocial && !$unknownSend)
                                <span class="select-control">
                                    <select id="telegram-action-{{ $publication->id }}" name="telegram_publication_actions[{{ $publication->id }}]">
                                        <option value="">Без изменений</option>
                                        @foreach($actions as $action)
                                            <option value="{{ $action }}" @selected(old('telegram_publication_actions.'.$publication->id) === $action)>{{ $actionLabels[$action] }}</option>
                                        @endforeach
                                    </select>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#chevron-down"/></svg>
                                </span>
                            @endif
                        </div>
                    @endif
                @endforeach
                @if($availableSocialChats->isNotEmpty() && $canPublishNew)
                    @if($manageSocial)
                        <p>{{ $existingSocialChats !== [] ? 'Опубликовать в других группах' : 'Опубликовать в Telegram' }}</p>
                        <small>Выберите группы для отправки.</small>
                    @else
                        <input type="hidden" name="publish_to_telegram" value="0">
                        <label class="check-label quick-event-dialog__game-toggle">
                            <input type="checkbox" name="publish_to_telegram" value="1" @checked($socialSelected)>
                            <span>Опубликовать в Telegram</span>
                        </label>
                    @endif
                    <div class="field-group">
                    <label for="telegram-publication-mode">Формат публикации</label>
                    <span class="select-control"><select id="telegram-publication-mode" name="telegram_publication_mode">
                        <option value="card" @selected(old('telegram_publication_mode', $socialEvent?->draft_telegram_publication_mode ?? 'card') === 'card')>Карточка мероприятия</option>
                        <option value="card_with_poll" @selected(old('telegram_publication_mode', $socialEvent?->draft_telegram_publication_mode ?? 'card') === 'card_with_poll')>Карточка + опрос Telegram</option>
                    </select><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#chevron-down"/></svg></span>
                    </div>
                    <small>Опрос с записью на портале доступен для бесплатных открытых игр и тренировок с подтверждённым временем, без аренды и отдельного допуска к игре. Для остальных мероприятий выберите карточку.</small>
                    @error('telegram_publication_mode') <p class="text-danger">{{ $message }}</p> @enderror
                    @foreach($availableSocialChats as $socialChat)
                        <label class="check-label quick-event-dialog__game-toggle">
                            <input type="checkbox" name="telegram_chat_ids[]" value="{{ $socialChat->id }}" @checked(in_array((string) $socialChat->id, $chosenSocialChats, true))>
                            <span>{{ $socialChat->title ?: 'Чат '.$socialChat->telegram_chat_id }}</span>
                        </label>
                    @endforeach
                @endif
                <small>Публикуются открытые мероприятия с установленной датой и временем. При изменениях существующие посты обновляются. Выбранные действия выполняются после применения. Повторная публикация заменяет прежнюю карточку, перезапуск закрывает старый опрос. Участники на портале сохраняются.</small>
                @error('telegram_publication_actions') <p role="alert">{{ $message }}</p> @enderror
                @error('telegram_publication_actions.*') <p role="alert">{{ $message }}</p> @enderror
                @error('telegram_chat_ids') <p class="text-danger">{{ $message }}</p> @enderror
                @error('telegram_chat_ids.*') <p class="text-danger">{{ $message }}</p> @enderror
            </details>
        </div>
    </details>
@elseif($standalonePublications)
    <p>Нет доступных групп Telegram для публикации.</p>
@endif
