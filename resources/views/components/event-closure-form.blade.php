@if($closureAllowed && $event->hasEnded() && app(\App\Modules\Event\Application\UseCases\SetEventClosureHandler::class)->supports($event))
    <details class="event-card">
        <summary>{{ $event->isClosed() ? 'Повторно открыть мероприятие' : 'Закрыть мероприятие' }}</summary>
        <p>{{ $event->isClosed() ? 'Снова будут доступны приглашения фактических участников и социальные действия. Старые приглашения не восстановятся.' : 'Действующие незавершённые приглашения прекратят действовать. Состав участников фиксируется, итоги доступны для просмотра. Расчёты продолжатся.' }}</p>
        <form method="POST" action="{{ route('events.closure', $event->routeIdentifier()) }}">
            @csrf @method('PATCH')
            <input type="hidden" name="closed" value="{{ $event->isClosed() ? '0' : '1' }}">
            <button class="btn btn--secondary btn--sm" type="submit">{{ $event->isClosed() ? 'Повторно открыть' : 'Подтвердить закрытие' }}</button>
        </form>
    </details>
@endif
