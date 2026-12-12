@if($court)
    <div wire:ignore style="min-width:0;width:100%">
        <p class="text-sm text-gray-500 dark:text-gray-400" style="margin-bottom:10px">
            Сначала сохраните изменения на остальных вкладках. 3D-модель сохраняется собственной кнопкой ниже.
            После сохранения модели для изменения других настроек откройте редактирование зала заново.
        </p>
        <iframe title="Редактор 3D-модели" loading="lazy"
            src="{{ route('backoffice.venues.courts.visual.edit', [$court->venue->routeIdentifier(), $court->routeIdentifier()]) }}"
            style="display:block;width:100%;height:min(68vh,720px);min-height:380px;border:0;border-radius:8px"
            referrerpolicy="same-origin"></iframe>
    </div>
@endif
