@php
    // Blade @include has its own variable scope: do not rely on the editor
    // partial to define this flag for sibling footer/dialog includes.
    $canEditPersonalProfile = isset($user) && ! $user->isBlocked() && (
        ! $profileConfirmed || app(\App\Modules\Identity\Application\Services\UserOperationalPermissionChecker::class)
            ->allows($user, \App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::EDIT_OWN_PROFILE)
    );
@endphp
    @if ($profileConfirmed && ! ($canEditPersonalProfile ?? false) && $activeProfileChangeRequest === null && isset($user) && ! $user->isBlocked())
        <dialog class="mskba-modal app-profile__request-dialog" data-profile-change-request-dialog
                aria-labelledby="app-profile-request-heading">
            <div class="mskba-modal__header app-profile__request-header">
                <h2 id="app-profile-request-heading">Изменение данных</h2>
                <button type="button" class="app-profile__dialog-close" data-profile-change-request-close aria-label="Закрыть">×</button>
            </div>
            <div class="mskba-modal__body mskba-scroll app-profile__request-body">
                <p>Проверь изменения и укажи причину изменения</p>
                <form method="POST" action="{{ route('account.profile-change-requests.store') }}" id="profile-change-request-form" class="app-profile__personal-form">
                    @csrf
                    <div class="app-profile__review-list" data-profile-review-summary aria-live="polite"></div>
                    @foreach(['first_name', 'last_name', 'middle_name', 'birth_date', 'gender'] as $field)
                        <input type="hidden" name="{{ $field }}" data-profile-review-value>
                    @endforeach
                    <div class="field-group">
                        <label for="profile-change-reason">Причина изменения</label>
                        <textarea id="profile-change-reason" name="reason" required minlength="10" maxlength="2000" rows="3" @if(session()->hasOldInput('reason')) data-profile-review-reason-restored @endif>{{ old('reason', 'ошибся, с кем не бывает') }}</textarea>
                        @error('reason') <small class="app-profile__error">{{ $message }}</small> @enderror
                    </div>
                </form>
            </div>
            <div class="mskba-modal__footer app-profile__request-footer">
                <button class="button secondary" type="button" data-profile-change-request-close>Отмена</button>
                <button type="submit" form="profile-change-request-form" class="button primary">Отправить заявку</button>
            </div>
        </dialog>
    @endif
