@php($draftApp = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app')
<section class="container app-account-section__inner" style="padding-block:24px">
    <header class="app-account-section__heading">
        <p><a href="{{ route('events.index') }}">← Мероприятия</a></p>
        <h1>Мои черновики</h1>
        <p>Не опубликованы и доступны только вам.</p>
    </header>
    <div style="display:grid;gap:12px">
        @forelse($drafts as $draft)
            <article class="panel {{ $draftApp ? '' : 'card' }}" style="padding:16px">
                <h2><a href="{{ route('events.show',$draft->routeIdentifier()) }}">{{ $draft->title }}</a></h2>
                <p class="muted">{{ $draft->type->label() }} · {{ $draft->venue?->name ?? 'Площадка не указана' }}</p>
                <a class="{{ $draftApp ? 'button secondary' : 'btn btn--secondary' }}" href="{{ route('events.show',$draft->routeIdentifier()) }}">Продолжить подготовку</a>
            </article>
        @empty
            <p class="muted">У вас пока нет черновиков.</p>
        @endforelse
    </div>
    {{ $drafts->links() }}
</section>
