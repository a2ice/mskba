<section class="schedule-inquiry-drawer" data-schedule-inquiry hidden aria-label="Уточнение аренды">
    <div class="schedule-inquiry-drawer__header">
        <h3>Уточнить аренду</h3>
        <button type="button" class="button secondary" data-inquiry-back>К расписанию</button>
    </div>
    <p data-inquiry-selection class="schedule-inquiry-drawer__selection"></p>
    <p class="muted">Уточним доступность и условия аренды. Выбранное время не резервируется, оплата не требуется.</p>
    <p role="status" aria-live="polite" data-inquiry-status></p>
    <form data-inquiry-form hidden>
        <label class="field-group">
            <span>Ваш вопрос</span>
            <textarea name="note" rows="4" maxlength="4000" placeholder="Например, свободен ли зал в это время и сколько стоит аренда?"></textarea>
        </label>
        <p data-inquiry-account-note class="muted"></p>
        <div class="schedule-inquiry-drawer__actions">
            <button type="submit" class="button primary" name="next" value="send" data-inquiry-send disabled>Отправить вопрос</button>
            <button type="submit" class="button secondary" name="next" value="login" data-inquiry-login hidden disabled>У меня уже есть аккаунт</button>
        </div>
    </form>
    <button type="button" class="button secondary" data-inquiry-retry hidden>Повторить проверку</button>
    <a class="button primary" data-inquiry-result hidden>Открыть переписку</a>
    <aside data-inquiry-contacts hidden class="schedule-inquiry-drawer__contacts" aria-label="Закреплённый менеджер MSKBA">
        <h4>Закреплённый менеджер MSKBA</h4>
        <p data-inquiry-manager-name hidden></p>
        <div data-inquiry-contact-list class="schedule-inquiry-drawer__actions"></div>
        <small>При отправке вопроса через портал ответ сохранится в переписке.</small>
    </aside>
</section>
