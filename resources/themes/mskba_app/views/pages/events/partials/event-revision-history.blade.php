@if($event->venueRevisions->isNotEmpty())
    <section class="panel app-venue-block" id="event-revision-history" aria-labelledby="event-revision-history-heading">
        <header class="app-venue-block__header"><h2 id="event-revision-history-heading">История изменений места и времени</h2></header>
        @foreach($event->venueRevisions->sortByDesc('revision') as $revision)
            @php
                $oldStart = $revision->previous_starts_at?->setTimezone($timezone);
                $oldEnd = $revision->previous_ends_at?->setTimezone($timezone);
                $newStart = $revision->next_starts_at?->setTimezone($timezone);
                $newEnd = $revision->next_ends_at?->setTimezone($timezone);
                $formatTime = fn ($value) => $value?->format('d.m.Y H:i') ?? 'Не определено';
                $duration = fn ($start, $end) => $start && $end ? (int) round(($end->getTimestamp() - $start->getTimestamp()) / 60) : null;
                $oldDuration = $duration($oldStart, $oldEnd);
                $newDuration = $duration($newStart, $newEnd);
                $formatDuration = fn ($value) => $value !== null ? $value.' мин.' : 'Не определена';
                $formatScope = fn ($value) => $value !== null ? (\App\Modules\Event\Domain\Enums\VenueBookingScopeEnum::tryFrom($value)?->label() ?? 'Не определена') : 'Не определена';
                $changes = [];
                if ((string) $revision->previous_venue_id !== (string) $revision->next_venue_id) {
                    $changes['Площадка'] = [$revision->previousVenue?->name ?? 'Площадка удалена', $revision->nextVenue?->name ?? 'Площадка удалена'];
                }
                if ((string) $revision->previous_court_id !== (string) $revision->next_court_id) {
                    $changes['Зал'] = [
                        $revision->previousCourt?->name ?? ($revision->previous_court_id ? 'Зал удалён' : 'Любой зал'),
                        $revision->nextCourt?->name ?? ($revision->next_court_id ? 'Зал удалён' : 'Любой зал'),
                    ];
                }
                if ($revision->previous_scope !== $revision->next_scope) {
                    $changes['Игровая зона'] = [$formatScope($revision->previous_scope), $formatScope($revision->next_scope)];
                }
                if ($oldStart?->getTimestamp() !== $newStart?->getTimestamp()) {
                    $changes['Начало'] = [$formatTime($oldStart), $formatTime($newStart)];
                }
                if ($oldEnd?->getTimestamp() !== $newEnd?->getTimestamp()) {
                    $changes['Окончание'] = [$formatTime($oldEnd), $formatTime($newEnd)];
                }
                if ($oldDuration !== $newDuration) {
                    $changes['Длительность'] = [$formatDuration($oldDuration), $formatDuration($newDuration)];
                }
            @endphp
            <article class="app-event-revision" data-event-revision="{{ $revision->revision }}">
                <p class="muted"><time datetime="{{ $revision->created_at?->toIso8601String() }}">{{ $revision->created_at?->setTimezone($timezone)->format('d.m.Y H:i') }}</time></p>
                @foreach($changes as $label => [$before, $after])
                    <p><strong>{{ $label }}:</strong> {{ $before }} → {{ $after }}</p>
                @endforeach
                @if($changes === [])<p class="muted">Изменения места и времени не зафиксированы.</p>@endif
                @if(filled($revision->reason))<p class="muted">{{ $revision->reason }}</p>@endif
            </article>
        @endforeach
    </section>
@endif
