@php
    $courtData = [
        'name' => $model->name, 'environment' => $model->environment?->value ?? '',
        'hoops_count' => $model->hoops_count, 'surface_type' => $model->surface_type?->value,
        'length_meters' => $model->length_meters, 'width_meters' => $model->width_meters,
        'ceiling_height_meters' => $model->ceiling_height_meters, 'marking_condition' => $model->marking_condition?->value,
        'visual_settings' => $model->visual_settings, 'amenity_ids' => $model->amenities->pluck('id')->all(),
    ];
    $passageTargets = $model->venue->courts()->where('id', '!=', $model->id)->orderBy('sort_order')->get();
    $mediaUrls = $model->media()->whereIn('collection', ['court_banner', 'court_center_logo'])->get()->keyBy('collection');
@endphp
<label class="check-label">
    <input type="checkbox" name="save_visual_configuration" value="1" @checked($model->visual_settings !== null)>
    <span>Сохранить визуальную конфигурацию зала (включая цвета, стены, баннер и логотип)</span>
</label>
<div class="venue-r56-edit-grid">
    @include('venues.partials.court-configurator-preview', ['courtEditor' => true])
    <div data-court-list class="venue-r56-edit-fields">
        @include('venues.partials.court-configurator-edit-row', ['court' => $courtData, 'index' => 0, 'mediaUrls' => $mediaUrls])
    </div>
</div>
