<div class="event-invite-link-fields" data-invite-link-fields>
    <label class="field-group">
        <span>Тип ссылки</span>
        <span class="select-control"><select name="link_type" data-invite-link-kind>
            <option value="individual" @selected(old('link_type','individual') === 'individual')>Индивидуальная</option>
            <option value="shared" @selected(old('link_type') === 'shared')>Общая</option>
        </select><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="#chevron-down"/></svg></span>
    </label>
    <p class="muted" data-invite-link-description>Для одного человека. После подтверждённого ответа ссылка закрепляется за одним аккаунтом.</p>
    @include('components.event-invitation-expiry-fields')
</div>
