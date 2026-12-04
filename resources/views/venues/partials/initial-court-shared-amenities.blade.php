@php
    $commonAmenities = $commonAmenities ?? \App\Modules\Venue\Domain\Models\Amenity::query()
        ->where('scope', 'venue')->where('is_active', true)->orderBy('sort_order')->get();
    $selectedCommon = array_map('intval', (array) old('amenity_ids', []));
@endphp
<fieldset class="venue-court-creator__shared">
        <legend>Общие удобства площадки</legend>
        <div class="venue-court-entry__choices">
            @foreach($commonAmenities as $amenity)
                <label @if($useWizard ?? false) class="switch-label" @endif>
                    <input type="checkbox" name="amenity_ids[]" value="{{ $amenity->id }}"
                        @checked(in_array((int) $amenity->id, $selectedCommon, true))>
                    <span>{{ $amenity->name }}</span>
                </label>
            @endforeach
        </div>
    </fieldset>
