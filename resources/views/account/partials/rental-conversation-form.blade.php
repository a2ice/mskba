@if(session('rental_error'))
    <p role="alert">{{ session('rental_error') }}</p>
@endif
@error('body')<p role="alert">{{ $message }}</p>@enderror
@if(!request()->filled('before_id') && $card['unread_count'] > 0 && $messages->isNotEmpty())
    <form data-rental-read-form method="POST" action="{{ route('account.rental-conversations.read', $edge) }}">
        @csrf
        <input type="hidden" name="message_id" value="{{ $messages->last()['message_id'] }}">
        <button type="submit" class="{{ $buttonClass }}">Отметить прочитанным</button>
    </form>
@endif
@if(($externalClaim ?? null) && $externalClaim['can_upload'])
    <details class="panel external-claim-upload"><summary>Прикрепить документ</summary>
    <form action="{{ route('account.external-rental-claims.upload', $externalClaim['id']) }}" method="POST" enctype="multipart/form-data">
        @csrf
        <input type="hidden" name="client_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
        <label class="field-group">Документ для переписки<input type="file" name="attachment" accept="image/jpeg,image/png,application/pdf,text/plain" required></label>
        <button class="{{ $buttonClass }}" type="submit">Отправить документ</button>
    </form>
    </details>
@endif
@if(($externalClaim['status'] ?? null) === 'blocked')
    <p role="status">Переписка по заявке заблокирована.</p>
@else
<form class="{{ $formClass }}" method="POST" action="{{ route('account.rental-conversations.store', $edge) }}">
    @csrf
    <input type="hidden" name="client_id" value="{{ old('client_id', (string) \Illuminate\Support\Str::uuid()) }}">
    <label for="rental-message-body">Сообщение</label>
    <textarea data-message-submit-shortcut id="rental-message-body" name="body" rows="3" maxlength="4000" required placeholder="Введите сообщение…">{{ old('body') }}</textarea>
    @include('components.message-submit-hint')
    <button class="{{ $buttonClass }}" type="submit">Отправить</button>
</form>
@endif
