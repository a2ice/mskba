<div class="event-invite-link-fields" data-invite-link-fields>
    <label class="field-group">
        <span>Тип ссылки</span>
        <span class="select-control"><select name="link_type" data-invite-link-kind>
            <option value="individual" @selected(old('link_type','individual') === 'individual')>Индивидуальная</option>
            <option value="shared" @selected(old('link_type') === 'shared')>Общая</option>
        </select><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="#chevron-down"/></svg></span>
    </label>
    <p class="muted" data-invite-link-description>Для одного человека. После подтверждённого ответа ссылка закрепляется за одним аккаунтом.</p>
    <div class="event-invite-link-expiry">
        <label class="field-group">
            <span>Срок действия</span>
            <span class="select-control"><select name="expiry_unit" data-invite-expiry-unit>
                <option value="hours" @selected(old('expiry_unit') === 'hours')>Часы</option>
                <option value="days" @selected(old('expiry_unit','days') === 'days')>Дни</option>
                <option value="until_closed" @selected(old('expiry_unit') === 'until_closed')>До закрытия мероприятия</option>
            </select><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="#chevron-down"/></svg></span>
        </label>
        <label class="field-group" data-invite-expiry-amount><span data-invite-expiry-label>Количество дней</span><input type="number" name="days" min="1" max="30" value="{{ old('days',7) }}" required></label>
    </div>
    <p class="muted">Закрытие мероприятия прекращает действие всех незавершённых приглашений.</p>
</div>
