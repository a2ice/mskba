<?php

namespace App\Modules\Venue\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\Venue\Application\Services\VenueCommercialAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Application\Services\VenueCourtGalleryManager;
use App\Modules\Venue\Application\Services\VenueCourtFacilitiesSynchronizer;
use App\Modules\Venue\Domain\Enums\VenueSurfaceTypeEnum;
use App\Modules\Venue\Domain\Enums\VenueCourtEnvironmentEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class VenueCourtController extends Controller
{
    public function index(
        Request $request,
        string $venue,
        CurrentActorResolver $actors,
        VenueAccessResolver $access,
        VenueCourtGalleryManager $gallery,
        VenueCommercialAccess $commercial,
    ): Response {
        $venueModel = Venue::query()->with('creatorActor')
            ->whereRouteIdentifier($venue)->firstOrFail();
        $actor = $actors->resolveForRequest($request);
        $canManageVenue = $access->canManage($request->user(), $venueModel, $actor);
        $venueModel->load(['courts', 'courts.amenities', 'characteristics']);
        $courts = $canManageVenue ? $venueModel->courts
            : $venueModel->courts->filter(
                fn (VenueCourt $court) => $access->canManageCourt($request->user(), $court, $actor)
                    || $access->canEditCourtSchedule($request->user(), $court, $actor)
                    || ($request->user() !== null
                        && $commercial->allowsForCourt($request->user(), $court, VenuePermissionEnum::MANAGE_BOOKING_POLICY))
            )->values();
        abort_if($courts->isEmpty(), 403);
        $policy = $this->activePolicy($venueModel);
        $parentHoops = (int) ($venueModel->characteristics?->hoops_count ?? 1);
        $parentHoops = in_array($parentHoops, [1, 2], true) ? $parentHoops : 1;
        $courtPhotos = $courts
            ->mapWithKeys(fn (VenueCourt $court): array => [$court->id => $gallery->gallery($court)])
            ->all();

        return ThemeResolver::page('venues.courts', [
            'venue' => $venueModel,
            'courts' => $courts,
            'canManageVenue' => $canManageVenue,
            'canManageCourt' => $courts->mapWithKeys(fn (VenueCourt $court): array => [
                $court->id => $access->canManageCourt($request->user(), $court, $actor),
            ])->all(),
            'canManageCourtMemberships' => $courts->mapWithKeys(fn (VenueCourt $court): array => [
                $court->id => $request->user() !== null
                    && $commercial->allowsForCourt($request->user(), $court, VenuePermissionEnum::MANAGE_MEMBERSHIPS),
            ])->all(),
            'canManageCourtPolicy' => $courts->mapWithKeys(fn (VenueCourt $court): array => [
                $court->id => $request->user() !== null
                    && $commercial->allowsForCourt($request->user(), $court, VenuePermissionEnum::MANAGE_BOOKING_POLICY),
            ])->all(),
            'canManageCourtSchedule' => $courts->mapWithKeys(fn (VenueCourt $court): array => [
                $court->id => $access->canEditCourtSchedule($request->user(), $court, $actor),
            ])->all(),
            'surfaceTypes' => VenueSurfaceTypeEnum::cases(),
            'courtEnvironments' => VenueCourtEnvironmentEnum::cases(),
            'courtAmenities' => \App\Modules\Venue\Domain\Models\Amenity::query()
                ->where('scope', 'court')->where('is_active', true)
                ->orderBy('sort_order')->get(),
            'courtPhotos' => $courtPhotos,
            'courtDefaults' => [
                'hoops_count' => $parentHoops,
                'allows_whole' => $policy?->allows_whole ?? true,
                'allows_halves' => $parentHoops >= 2 && ($policy?->allows_halves ?? false),
            ],
        ]);
    }

    public function store(
        Request $request,
        string $venue,
        CurrentActorResolver $actors,
        VenueAccessResolver $access,
    ): RedirectResponse {
        $venueModel = $this->managedVenue($request, $venue, $actors, $access);
        $validated = $request->validate($this->courtRules());
        $policy = $this->activePolicy($venueModel);
        $parentHoops = (int) ($venueModel->characteristics()->value('hoops_count') ?? 1);
        $hoopsCount = isset($validated['hoops_count'])
            ? (int) $validated['hoops_count']
            : (in_array($parentHoops, [1, 2], true) ? $parentHoops : 1);
        $supportsHalves = $hoopsCount >= 2;
        $allowsWhole = array_key_exists('allows_whole', $validated)
            ? $request->boolean('allows_whole')
            : ($policy?->allows_whole ?? true);
        $allowsHalves = $supportsHalves && (array_key_exists('allows_halves', $validated)
            ? $request->boolean('allows_halves')
            : ($policy?->allows_halves ?? false));

        DB::transaction(function () use ($venueModel, $validated, $hoopsCount, $supportsHalves, $allowsWhole, $allowsHalves): void {
            Venue::query()->whereKey($venueModel->id)->lockForUpdate()->firstOrFail();
            $hasCourt = VenueCourt::query()->where('venue_id', $venueModel->id)->lockForUpdate()->exists();
            $nextOrder = (int) VenueCourt::query()->where('venue_id', $venueModel->id)->max('sort_order') + 10;

            $createdCourt = VenueCourt::query()->create([
                'venue_id' => $venueModel->id,
                'name' => trim($validated['name']),
                'alias' => $this->uniqueAlias(
                    $venueModel,
                    $validated['alias'] ?? null,
                    $validated['name'],
                ),
                'sort_order' => isset($validated['sort_order']) ? (int) $validated['sort_order'] : $nextOrder,
                'is_primary' => ! $hasCourt,
                'hoops_count' => $hoopsCount,
                'surface_type' => $validated['surface_type'] ?? null,
                'length_meters' => $validated['length_meters'] ?? null,
                'width_meters' => $validated['width_meters'] ?? null,
                'environment' => $validated['environment'] ?? null,
                'short_description' => $validated['short_description'] ?? null,
                'full_description' => $validated['full_description'] ?? null,
                'supports_halves' => $supportsHalves,
                'allows_whole' => $allowsWhole,
                'allows_halves' => $allowsHalves,
            ]);
            app(VenueCourtFacilitiesSynchronizer::class)->sync(
                $createdCourt, (array) ($validated['amenity_ids'] ?? []),
            );
        });

        return redirect()
            ->route('account.venues.courts.index', $venueModel->routeIdentifier())
            ->with('status', 'Зал / корт добавлен.');
    }

    public function visualEditor(string $venue, string $court): Response
    {
        $venue = Venue::query()->whereRouteIdentifier($venue)->firstOrFail();
        abort_unless(\App\Filament\Backoffice\Resources\Venues\VenueResource::canEdit($venue), 403);
        $court = $this->courtForVenue($venue, $court);

        return response()->view('filament.backoffice.resources.venues.court-visual-embedded', compact('venue', 'court'))
            ->header('X-Frame-Options', 'SAMEORIGIN')->header('Cache-Control', 'private, no-store');
    }

    public function update(
        Request $request,
        string $venue,
        string $court,
        CurrentActorResolver $actors,
        VenueAccessResolver $access,
    ): RedirectResponse {
        $venueModel = Venue::query()->with('creatorActor')
            ->whereRouteIdentifier($venue)->firstOrFail();
        $courtModel = $this->courtForVenue($venueModel, $court);
        $backoffice = $request->routeIs('backoffice.venues.courts.visual.update');
        if ($backoffice) {
            abort_unless(\App\Filament\Backoffice\Resources\Venues\VenueResource::canEdit($venueModel), 403);
            // The visual editor does not edit aliases, order, rental options or descriptions.
            $request->merge([
                'alias' => $courtModel->alias,
                'sort_order' => $courtModel->sort_order,
            ]);
            $request->request->remove('short_description');
            $request->request->remove('full_description');
        } else {
            abort_unless($access->canManageCourt($request->user(), $courtModel, $actors->resolveForRequest($request)), 403);
        }
        // The shared configurator posts one nested row; older clients keep their flat contract.
        $visualRow = $request->input('initial_courts.0');
        $visualAttributes = [];
        $uploads = [];
        if (is_array($visualRow)) {
            $request->merge(array_intersect_key($visualRow, array_flip(['name', 'environment', 'hoops_count', 'surface_type', 'length_meters', 'width_meters', 'amenity_ids'])));
            $request->merge(['amenity_ids' => $visualRow['amenity_ids'] ?? []]);
            if ($request->boolean('save_visual_configuration')) {
                $visualAttributes = \App\Modules\Venue\Application\Services\VenueCourtVisualConfiguration::attributes($visualRow, 0);
                foreach ($visualAttributes['visual_settings']['passages'] ?? [] as $index => $passage) {
                    if ($passage['type'] === 'passage' && ! $venueModel->courts()->where('id', '!=', $courtModel->id)->whereKey($passage['target_court_id'])->exists()) {
                        throw ValidationException::withMessages(['initial_courts.0.visual_settings.passages.'.$index.'.target_court_id' => 'Можно выбрать только другой зал этой площадки.']);
                    }
                }
                foreach ([
                    'banner_image' => ['court_banner', ($visualAttributes['visual_settings']['banner']['mode'] ?? null) === 'image'],
                    'center_logo_image' => ['court_center_logo', (bool) ($visualAttributes['visual_settings']['center_logo']['enabled'] ?? false)],
                ] as $field => [$collection, $enabled]) {
                    $key = 'initial_courts.0.'.$field;
                    $request->validate([$key => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000']]);
                    if (! $enabled) continue;
                    if ($request->hasFile($key)) {
                        $uploads[$collection] = $request->file($key)->get();
                    } elseif (! $courtModel->media()->where('collection', $collection)->exists()) {
                        throw ValidationException::withMessages([$key => 'Загрузите изображение.']);
                    }
                }
            }
        }
        $rules = $this->courtRules($venueModel, $courtModel);
        $rules['sort_order'] = ['required', 'integer', 'min:0', 'max:65535'];
        $validated = $request->validate($rules);
        DB::transaction(function () use ($venueModel, $courtModel, $validated, $request, $visualAttributes, $backoffice): void {
            Venue::query()->whereKey($venueModel->id)->lockForUpdate()->firstOrFail();
            $lockedCourt = VenueCourt::query()
                ->where('venue_id', $venueModel->id)
                ->whereKey($courtModel->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($backoffice) {
                $version = $request->input('court_edit_version');
                if (! is_string($version) || ! hash_equals(\App\Filament\Backoffice\Resources\Venues\Support\VenueCourtConditionFormState::version($lockedCourt), $version)) {
                    throw ValidationException::withMessages(['court_edit_version' => 'Зал изменён после открытия редактора. Обновите редактор и повторите изменение.']);
                }
            }
            $hoopsCount = (int) ($validated['hoops_count'] ?? $lockedCourt->hoops_count ?? 1);
            $supportsHalves = $hoopsCount >= 2;

            if ($lockedCourt->supports_halves && ! $supportsHalves) {
                $this->assertNoFutureHalfBookings($venueModel, $lockedCourt);
            }

            $lockedCourt->update([
                ...$visualAttributes,
                'name' => trim($validated['name']),
                'alias' => $this->uniqueAlias(
                    $venueModel,
                    $validated['alias'] ?? null,
                    $validated['name'],
                    $lockedCourt->id,
                ),
                'sort_order' => (int) $validated['sort_order'],
                'hoops_count' => $hoopsCount,
                'surface_type' => $validated['surface_type'] ?? null,
                'length_meters' => $validated['length_meters'] ?? null,
                'width_meters' => $validated['width_meters'] ?? null,
                'environment' => $validated['environment'] ?? null,
                ...array_intersect_key($validated, array_flip(['short_description', 'full_description'])),
                'supports_halves' => $supportsHalves,
                'allows_whole' => $backoffice ? $lockedCourt->allows_whole : $request->boolean('allows_whole'),
                'allows_halves' => $supportsHalves && ($backoffice ? $lockedCourt->allows_halves : $request->boolean('allows_halves')),
            ]);
            app(VenueCourtFacilitiesSynchronizer::class)->sync(
                $lockedCourt, (array) ($validated['amenity_ids'] ?? []),
            );
        });

        $warnings = [];
        foreach ($uploads as $collection => $contents) {
            try {
                app(\App\Modules\Venue\Application\Services\VenueCourtBannerManager::class)
                    ->storeNew($courtModel->fresh(), $contents, $collection, true);
            } catch (\Throwable $exception) {
                report($exception);
                $warnings[] = 'Не удалось сохранить изображение: '.$collection.'. Повторите загрузку.';
            }
        }
        return ($backoffice && $request->boolean('embedded')
            ? redirect()->route('backoffice.venues.courts.visual.edit', [$venueModel->routeIdentifier(), $courtModel->routeIdentifier()])
            : ($backoffice
            ? redirect(\App\Filament\Backoffice\Resources\Venues\VenueResource::getUrl('court-visual', [
                'record' => $venueModel->id, 'court' => $courtModel->id,
            ], panel: 'backoffice'))
            : redirect()->route('account.venues.courts.index', $venueModel->routeIdentifier())))
            ->with('status', 'Зал / корт обновлён.')
            ->with('error', $warnings === [] ? null : implode(' ', $warnings));
    }

    public function makePrimary(
        Request $request,
        string $venue,
        string $court,
        CurrentActorResolver $actors,
        VenueAccessResolver $access,
    ): RedirectResponse {
        $venueModel = $this->managedVenue($request, $venue, $actors, $access);
        $courtModel = $this->courtForVenue($venueModel, $court);

        DB::transaction(function () use ($venueModel, $courtModel): void {
            Venue::query()->whereKey($venueModel->id)->lockForUpdate()->firstOrFail();
            VenueCourt::query()
                ->where('venue_id', $venueModel->id)
                ->where('is_primary', true)
                ->whereKeyNot($courtModel->id)
                ->update(['is_primary' => false]);
            $courtModel->forceFill(['is_primary' => true])->save();
        });

        return redirect()
            ->route('account.venues.courts.index', $venueModel->routeIdentifier())
            ->with('status', 'Основной зал изменён.');
    }

    public function destroy(
        Request $request,
        string $venue,
        string $court,
        CurrentActorResolver $actors,
        VenueAccessResolver $access,
    ): RedirectResponse {
        $venueModel = $this->managedVenue($request, $venue, $actors, $access);
        $courtModel = $this->courtForVenue($venueModel, $court);

        try {
            DB::transaction(function () use ($venueModel, $courtModel): void {
                Venue::query()->whereKey($venueModel->id)->lockForUpdate()->firstOrFail();
                $courts = VenueCourt::query()
                    ->where('venue_id', $venueModel->id)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($courts->count() <= 1) {
                    throw new \DomainException('У площадки должен оставаться хотя бы один зал.');
                }

                if ($this->courtHasReferences($courtModel)) {
                    throw new \DomainException('Нельзя удалить зал, пока с ним связаны бронирования или мероприятия.');
                }

                $wasPrimary = (bool) $courtModel->is_primary;
                $courtModel->delete();

                if ($wasPrimary) {
                    $replacement = $courts->first(fn (VenueCourt $item): bool => $item->id !== $courtModel->id);
                    $replacement?->forceFill(['is_primary' => true])->save();
                }
            });
        } catch (\DomainException $exception) {
            return redirect()
                ->route('account.venues.courts.index', $venueModel->routeIdentifier())
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('account.venues.courts.index', $venueModel->routeIdentifier())
            ->with('status', 'Зал удалён.');
    }

    /** @return array<string, mixed> */
    private function courtRules(?Venue $venue = null, ?VenueCourt $court = null): array
    {
        $aliasRules = ['nullable', 'string', 'max:120'];
        if ($venue !== null && $court !== null) {
            $aliasRules[] = Rule::unique('venue_courts', 'alias')
                ->where(fn ($query) => $query->where('venue_id', $venue->id))
                ->ignore($court->id);
        }

        return [
            'name' => ['required', 'string', 'max:120'],
            'alias' => $aliasRules,
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'hoops_count' => ['nullable', 'integer', Rule::in([1, 2])],
            'surface_type' => ['nullable', Rule::enum(VenueSurfaceTypeEnum::class)],
            'length_meters' => ['nullable', 'numeric', 'between:1,200', 'required_with:width_meters'],
            'width_meters' => ['nullable', 'numeric', 'between:1,200', 'required_with:length_meters'],
            'environment' => ['required', Rule::enum(VenueCourtEnvironmentEnum::class)],
            'short_description' => ['nullable', 'string', 'max:500'],
            'full_description' => ['nullable', 'string', 'max:10000'],
            'amenity_ids' => ['nullable', 'array'],
            'amenity_ids.*' => ['integer', 'distinct', 'exists:amenities,id'],
            'allows_whole' => ['nullable', 'boolean'],
            'allows_halves' => ['nullable', 'boolean'],
        ];
    }

    private function managedVenue(
        Request $request,
        string $identifier,
        CurrentActorResolver $actors,
        VenueAccessResolver $access,
    ): Venue {
        $venue = Venue::query()
            ->with('creatorActor')
            ->whereRouteIdentifier($identifier)
            ->firstOrFail();
        $actor = $actors->resolveForRequest($request);

        abort_unless($access->canManage($request->user(), $venue, $actor), 403);

        return $venue;
    }

    private function courtForVenue(Venue $venue, string $identifier): VenueCourt
    {
        return VenueCourt::query()
            ->where('venue_id', $venue->id)
            ->whereRouteIdentifier($identifier)
            ->firstOrFail();
    }

    private function activePolicy(Venue $venue): ?VenueBookingPolicy
    {
        return VenueBookingPolicy::query()
            ->where('venue_id', $venue->id)
            ->where('active_marker', true)
            ->first();
    }

    private function assertNoFutureHalfBookings(Venue $venue, VenueCourt $court): void
    {
        $hasFutureHalfBooking = DB::table('venue_bookings')
            ->where('venue_id', $venue->id)
            ->where('venue_court_id', $court->id)
            ->whereIn('scope', [VenueBookingScopeEnum::HALF_A->value, VenueBookingScopeEnum::HALF_B->value])
            ->whereIn('status', VenueBookingStatusEnum::occupyingValues())
            ->where('ends_at', '>', now())
            ->exists();

        if ($hasFutureHalfBooking) {
            throw ValidationException::withMessages([
                'hoops_count' => 'Нельзя уменьшить количество колец: у этого зала есть будущие бронирования отдельных половин.',
            ]);
        }
    }

    private function courtHasReferences(VenueCourt $court): bool
    {
        return DB::table('venue_booking_quotes')->where('venue_court_id', $court->id)->exists()
            || DB::table('venue_bookings')->where('venue_court_id', $court->id)->exists()
            || DB::table('events')->where('venue_court_id', $court->id)->exists();
    }

    private function uniqueAlias(
        Venue $venue,
        ?string $requestedAlias,
        string $name,
        ?int $ignoreCourtId = null,
    ): string {
        $base = Str::slug(trim((string) ($requestedAlias ?: $name)));
        if ($base === '') {
            $base = 'court';
        }

        $candidate = $base;
        $suffix = 2;
        while (VenueCourt::withTrashed()
            ->where('venue_id', $venue->id)
            ->where('alias', $candidate)
            ->when($ignoreCourtId !== null, fn ($query) => $query->whereKeyNot($ignoreCourtId))
            ->exists()) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }
}
