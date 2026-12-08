<?php

namespace App\Modules\Venue\Presentation\Http\Requests;

use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Location\Application\DTO\CreateLocationDTO;
use App\Modules\Venue\Application\Services\VenueOwnershipClaimDraftManager;
use App\Modules\Venue\Application\Services\VenueProximityService;
use App\Modules\Venue\Application\Services\VenueCourtVisualConfiguration;
use App\Modules\Venue\Domain\Enums\VenueCreationRoleEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Domain\Enums\VenueSurfaceTypeEnum;
use App\Modules\Venue\Domain\Enums\VenueCourtEnvironmentEnum;
use App\Modules\Venue\Presentation\Http\Requests\Concerns\InteractsWithVenueTags;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateVenueRequest extends FormRequest
{
    use InteractsWithVenueTags;

    public function authorize(): bool
    {
        return ! ($this->user()?->isBlocked() ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...VenueOwnershipClaimDraftManager::uploadRules(),
            'creation_role' => ['sometimes', Rule::enum(VenueCreationRoleEnum::class)],
            'telegram_flow' => ['sometimes', 'accepted'],
            'name' => ['required', 'string', 'min:3', 'max:255'],
            'initial_courts' => ['required', 'array', 'min:1', 'max:10'],
            'initial_courts.*.name' => ['required', 'string', 'min:2', 'max:120'],
            'initial_courts.*.environment' => ['required', Rule::enum(VenueCourtEnvironmentEnum::class)],
            'initial_courts.*.hoops_count' => ['nullable', 'integer', 'between:1,2'],
            'initial_courts.*.length_meters' => ['nullable', 'required_with:initial_courts.*.width_meters', 'numeric', 'between:1,200'],
            'initial_courts.*.width_meters' => ['nullable', 'required_with:initial_courts.*.length_meters', 'numeric', 'between:1,200'],
            'initial_courts.*.surface_type' => ['nullable', Rule::enum(VenueSurfaceTypeEnum::class)],
            ...VenueCourtVisualConfiguration::rules('initial_courts.*.'),
            'initial_courts.*.banner_image' => ['nullable', 'required_if:initial_courts.*.visual_settings.banner.mode,image', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
            'initial_courts.*.center_logo_image' => ['nullable', 'required_if:initial_courts.*.visual_settings.center_logo.enabled,1,true', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
            'initial_courts.*.amenity_ids' => ['nullable', 'array'],
            'initial_courts.*.amenity_ids.*' => ['integer', 'distinct', 'exists:amenities,id'],
            'amenity_ids' => ['nullable', 'array'],
            'amenity_ids.*' => ['integer', 'distinct', 'exists:amenities,id'],
            'photo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:max_width=6000,max_height=6000'],
            'type' => ['required', Rule::enum(VenueTypeEnum::class)],
            'access_type' => ['sometimes', Rule::in(['unknown', 'free', 'paid'])],
            'requires_booking_approval' => ['sometimes', 'boolean'],
            'short_description' => ['nullable', 'string', 'max:500'],
            'full_description' => ['nullable', 'string', 'max:10000'],
            'tags' => ['nullable', 'string', 'max:1000'],
            'raw_address' => ['nullable', 'string', 'max:1000'],
            'location' => ['required', 'array'],
            'location.raw_address' => ['required', 'string', 'max:1000'],
            'location.address_selected' => ['required', 'accepted'],
            'location.city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'location.district_id' => ['nullable', 'integer', 'exists:districts,id'],
            'location.city' => ['required', 'string', 'max:255'],
            'location.street' => ['required', 'string', 'max:255'],
            'location.building' => ['required', 'string', 'max:255'],
            'location.postal_code' => ['nullable', 'string', 'max:32'],
            'location.latitude' => ['required', 'numeric', 'between:-90,90'],
            'location.longitude' => ['required', 'numeric', 'between:-180,180'],
            'location.metro_station_ids' => ['nullable', 'array'],
            'location.metro_station_ids.*' => ['integer', 'distinct', 'exists:metro_stations,id'],
        ];
    }

    public function withValidator($validator): void
    {
        $this->addVenueTagValidation($validator);

        $validator->after(function ($validator): void {
            if ($this->input('creation_role') !== VenueCreationRoleEnum::REPRESENTATIVE->value
                && ($this->hasFile('ownership_documents') || $this->filled('ownership_evidence'))) {
                $validator->errors()->add('creation_role', 'Документы и подтверждение полномочий доступны только представителю площадки.');
            }
            $proximity = app(VenueProximityService::class);
            $type = VenueTypeEnum::tryFrom((string) $this->input('type'));
            $latitude = $this->input('location.latitude');
            $longitude = $this->input('location.longitude');
            $actor = app(CurrentActorResolver::class)->resolveForRequest($this);

            if (
                $type !== null
                && is_numeric($latitude)
                && is_numeric($longitude)
                && $proximity->existsNearCoordinates(
                    type: $type,
                    latitude: (float) $latitude,
                    longitude: (float) $longitude,
                    radiusMeters: $proximity->strongRadiusMeters(),
                    statuses: [VenueStatusEnum::CONFIRMED],
                )
            ) {
                $validator->errors()->add('location.raw_address', 'Рядом уже существует подтвержденная площадка такого типа.');
            }

            if ($actor !== null && $type !== null && is_numeric($latitude) && is_numeric($longitude)
                && $proximity->existsNearCoordinates(
                    type: $type,
                    latitude: (float) $latitude,
                    longitude: (float) $longitude,
                    radiusMeters: $proximity->strongRadiusMeters(),
                    statuses: [VenueStatusEnum::UNCONFIRMED, VenueStatusEnum::BLOCKED],
                    actor: $actor,
                )) {
                $validator->errors()->add('location.raw_address', 'Вы уже добавили площадку такого типа рядом с этой точкой.');
            }
        });
    }

    public function locationData(): CreateLocationDTO
    {
        return new CreateLocationDTO(
            rawAddress: $this->nullableString('location.raw_address') ?? $this->nullableString('raw_address'),
            cityId: $this->nullableInt('location.city_id'),
            districtId: $this->nullableInt('location.district_id'),
            city: $this->nullableString('location.city'),
            street: $this->nullableString('location.street'),
            building: $this->nullableString('location.building'),
            postalCode: $this->nullableString('location.postal_code'),
            latitude: $this->nullableFloat('location.latitude'),
            longitude: $this->nullableFloat('location.longitude'),
            metroStationIds: $this->metroStationIds(),
        );
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'название',
            'type' => 'тип площадки',
            'access_type' => 'условия оплаты',
            'initial_courts' => 'залы и корты',
            'initial_courts.*.name' => 'название зала или корта',
            'initial_courts.*.environment' => 'тип зала или корта',
            'short_description' => 'краткое описание',
            'full_description' => 'полное описание',
            'tags' => 'теги',
            'raw_address' => 'адрес',
            'location.raw_address' => 'адрес',
            'location.address_selected' => 'адрес из подсказки',
            'location.city_id' => 'город',
            'location.district_id' => 'район',
            'location.city' => 'город',
            'location.street' => 'улица',
            'location.building' => 'дом',
            'location.postal_code' => 'почтовый индекс',
            'location.latitude' => 'широта',
            'location.longitude' => 'долгота',
            'location.metro_station_ids' => 'ближайшее метро',
            'location.metro_station_ids.*' => 'станция метро',
        ];
    }

    private function nullableString(string $key): ?string
    {
        $value = $this->validated($key);

        return is_string($value) && trim($value) !== ''
            ? trim($value)
            : null;
    }

    private function nullableInt(string $key): ?int
    {
        $value = $this->validated($key);

        return is_numeric($value) && (int) $value > 0
            ? (int) $value
            : null;
    }

    private function nullableFloat(string $key): ?float
    {
        $value = $this->validated($key);

        return is_numeric($value)
            ? (float) $value
            : null;
    }

    /**
     * @return array<int>
     */
    private function metroStationIds(): array
    {
        $metroStationIds = $this->validated('location.metro_station_ids');

        if (! is_array($metroStationIds)) {
            return [];
        }

        return collect($metroStationIds)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }
}
