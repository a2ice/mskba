{{-- #1324: shared choice; UI Studio supplies a local action adapter. --}}
<div class="venue-play-actions">
    @if($rentalEnabled ?? false)
        <div class="venue-play-actions__row">
            <button type="button" class="button primary" data-venue-play-action="rental" @if($venuePlayLive ?? false) data-venue-rental-open data-venue-play-origin="choice" @endif>Арендовать площадку</button>
            <p>Выберите подходящее время для аренды площадки в расписании.</p>
        </div>
    @endif
    <div class="venue-play-actions__row">
        <button type="button" class="button primary" data-venue-play-action="{{ $hasEvents ? 'events' : 'create' }}" @if(($venuePlayLive ?? false) && !$hasEvents) data-quick-event-open data-quick-event-venue-id="{{ $venue->id }}" data-venue-play-origin="choice" @endif>{{ $hasEvents ? 'Участвовать в мероприятии' : 'Создать мероприятие' }}</button>
        <p>{{ $hasEvents ? 'Присоединяйтесь к ближайшим играм и тренировкам или организуйте свою.' : 'Организуйте свою игру или тренировку и пригласите других участников.' }}</p>
    </div>
    <div class="venue-play-actions__row">
        <button type="button" class="button secondary" data-venue-play-action="favorite" @if($venuePlayLive ?? false) data-venue-favorite-footer aria-pressed="false" disabled @endif><span data-venue-favorite-footer-label>Добавить в избранное</span></button>
        <p>Добавьте площадку в избранное, чтобы следить за новыми мероприятиями.</p>
    </div>
</div>
