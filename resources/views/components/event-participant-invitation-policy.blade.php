<div class="field-group">
    <label for="participant-invitation-policy">Участники могут приглашать друзей</label>
    <select class="form-control" id="participant-invitation-policy" name="participant_invitation_policy">
        @foreach(['auto'=>'Автоматически (открытое — да, закрытое или черновик — нет)', 'allow'=>'Разрешить', 'deny'=>'Запретить'] as $value => $label)
            <option value="{{ $value }}" @selected(old('participant_invitation_policy', $policyEvent->participant_invitation_policy ?? 'auto') === $value)>{{ $label }}</option>
        @endforeach
    </select>
    <small>Только для подтверждённых участников и при наличии мест. Приглашение не резервирует место.</small>
</div>
