@if($publicManager ?? null)
    <aside class="panel app-rental-pricing__panel card card-body" aria-label="Закреплённый менеджер MSKBA">
        <h3>Закреплённый менеджер MSKBA</h3>
        @if($publicManager['name'])<p>{{ $publicManager['name'] }}</p>@endif
        <p>Если удобнее, свяжитесь с менеджером напрямую:</p>
        <div class="app-rental-pricing__actions">
            @foreach($publicManager['contacts'] as $contact)
                <a class="button secondary btn btn--secondary btn--sm" href="{{ $contact['href'] }}">{{ $contact['value'] }}</a>
            @endforeach
        </div>
        <small>При отправке вопроса через портал ответ сохранится в переписке.</small>
    </aside>
@endif
