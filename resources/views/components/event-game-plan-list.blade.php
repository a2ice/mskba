{{-- List and confirmation dialog, mounted by the event game plan adapter. --}}
@php
    $planId = $planId ?? 'event-game-plan';
    $planApp = $planApp ?? true;
    $planPrimary = $planApp ? 'button primary' : 'btn btn--primary';
    $planSecondary = $planApp ? 'button secondary' : 'btn btn--secondary';
@endphp
<div class="event-game-plan" id="{{ $planId }}" data-game-plan>
    <div class="event-game-plan__list" data-game-plan-list></div>
    <div class="event-game-plan__trigger" data-game-plan-empty>
        <label class="check-label">
            <input type="checkbox" data-game-plan-first>
            <span>Создать игру внутри мероприятия</span>
        </label>
        <button type="button" class="modal-help-trigger" aria-label="Подсказка о создании игры"
                aria-describedby="{{ $planId }}-help" data-game-plan-help aria-expanded="false">?</button>
    </div>
    <p id="{{ $planId }}-help" class="modal-help-tooltip" role="tooltip" data-game-plan-help-text hidden>Можете сразу запланировать игры, которые вы хотите провести в рамках создаваемого мероприятия или сделать это позже.</p>
    <button class="event-game-plan__add" type="button" data-game-plan-add hidden>+ Добавить еще игру</button>
    <p class="event-game-editor__error" data-game-plan-error role="alert" hidden></p>
</div>
@include('components.event-game-delete-dialog', ['planId' => $planId, 'planApp' => $planApp])
@include('components.event-game-plan-styles')
@include('components.modal-help-tooltip-styles')
