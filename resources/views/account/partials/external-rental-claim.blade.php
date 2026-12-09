@php
    $claim = $externalClaim ?? null;
    $channels = \App\Modules\VenueBooking\Application\Services\VenueExternalRentalClaims::CHANNEL_LABELS;
@endphp
@if($claim)
    <details class="panel external-claim-review mskba-scroll" @if($errors->any()) open @endif>
        <summary style="cursor:pointer;padding:12px">
            <strong>Подтверждение внешней аренды</strong>
            <span class="muted"> · {{ $claim['status_label'] }}</span>
        </summary>
        <div style="display:grid;gap:12px;padding:0 12px 12px">
            <p>{{ \Carbon\CarbonImmutable::parse($claim['starts_at'])->setTimezone(config('app.timezone'))->format('d.m.Y H:i') }}–{{ \Carbon\CarbonImmutable::parse($claim['ends_at'])->setTimezone(config('app.timezone'))->format('H:i') }}</p>
            @if($errors->any())
                <p role="alert">{{ $errors->first() }}</p>
            @endif
            @if($claim['can_review'])
                <form action="{{ route('account.external-rental-claims.review', $claim['id']) }}" method="POST" enctype="multipart/form-data" style="display:grid;gap:10px">
                    @csrf
                    <input type="hidden" name="version" value="{{ $claim['version'] }}">
                    <label class="field-group">Канал бронирования
                        <span class="select-control"><select name="channel">
                            <option value="">Не определено</option>
                            @foreach($channels as $value => $label)
                                <option value="{{ $value }}" @selected(old('channel', $claim['channel']) === $value)>{{ $label }}</option>
                            @endforeach
                        </select></span>
                    </label>
                    <label class="field-group">Комментарий<textarea name="comment" rows="3" maxlength="4000">{{ old('comment', $claim['comment']) }}</textarea></label>
                    <label class="field-group">Добавить подтверждающий документ<input type="file" name="attachment" accept="image/jpeg,image/png,application/pdf,text/plain"></label>
                    <button class="{{ $buttonClass }}" type="submit">Сохранить уточнения</button>
                </form>
            @else
                <p><strong>Канал:</strong> {{ $channels[$claim['channel']] ?? 'Не определено' }}</p>
                @if($claim['comment'])<p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $claim['comment'] }}</p>@endif
            @endif
            @if($claim['preliminary_event_linked'] ?? false)<p>Предварительно связана с черновиком. Аренда ещё не подтверждена.</p>@endif
            @if($claim['event_link_url'] ?? null)<a class="{{ $buttonClass }}" href="{{ $claim['event_link_url'] }}">Связать с мероприятием</a>@endif
            @if($claim['source_check_label'] ?? null)<p role="status">{{ $claim['source_check_label'] }} Подтверждённая аренда не отменяется автоматически.</p>@endif
            @if($claim['review_reason'])<p><strong>Решение:</strong> {{ $claim['review_reason'] }}</p>@endif
            <strong>Подтверждающие документы</strong>
            @forelse(collect($claim['files'])->where('evidence', true) as $file)
                <a href="{{ $file['url'] }}" download style="overflow-wrap:anywhere">{{ $file['name'] }}</a>
            @empty
                <small class="muted">Пока нет документов.</small>
            @endforelse
            @if($claim['can_review'])
                @foreach(collect($claim['files'])->where('evidence', false)->where('from_chat', true) as $file)
                    <form action="{{ route('account.external-rental-claims.review', $claim['id']) }}" method="POST" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        @csrf
                        <input type="hidden" name="version" value="{{ $claim['version'] }}">
                        <input type="hidden" name="evidence_file_id" value="{{ $file['id'] }}">
                        <a href="{{ $file['url'] }}" download style="overflow-wrap:anywhere">{{ $file['name'] }}</a>
                        <button class="{{ $buttonClass }}" type="submit">Добавить из переписки</button>
                    </form>
                @endforeach
                <form action="{{ route('account.external-rental-claims.review', $claim['id']) }}" method="POST" style="display:grid;gap:10px">
                    @csrf
                    <input type="hidden" name="version" value="{{ $claim['version'] }}">
                    <label class="field-group">Решение
                        <select name="decision" required>
                            <option value="">Выберите решение</option>
                            <option value="confirm">Подтвердить</option>
                            <option value="reject">Отклонить</option>
                            <option value="block">Заблокировать заявку</option>
                        </select>
                    </label>
                    <label class="field-group">Обоснование<textarea name="reason" rows="2" required maxlength="4000"></textarea></label>
                    <label><input type="checkbox" name="verified" value="1"> При подтверждении: принадлежность аренды проверена</label>
                    <button class="{{ $buttonClass }}" type="submit">Применить решение</button>
                </form>
            @endif
        </div>
    </details>
@endif
