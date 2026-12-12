<?php

namespace App\Filament\Backoffice\Resources\Venues\Support;

use App\Filament\Backoffice\Resources\Venues\VenueResource;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\VenueCommercialAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\Services\MinorAmountParser;
use App\Modules\VenueBooking\Application\UseCases\PublishVenueBookingPolicyHandler;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use App\Support\Features\FeatureDisabledException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class VenueRentalPolicyEditor
{
    private const FIELDS = [
        'is_enabled' => 'rental_policy_enabled',
        'allows_whole' => 'rental_policy_allows_whole',
        'allows_halves' => 'rental_policy_allows_halves',
        'minimum_duration_minutes' => 'rental_policy_minimum_duration_minutes',
        'maximum_duration_minutes' => 'rental_policy_maximum_duration_minutes',
        'time_step_minutes' => 'rental_policy_time_step_minutes',
        'minimum_lead_time_minutes' => 'rental_policy_minimum_lead_time_minutes',
        'maximum_advance_days' => 'rental_policy_maximum_advance_days',
        'currency' => 'rental_policy_currency',
        'hold_duration_minutes' => 'rental_policy_hold_duration_minutes',
        'external_hold_required' => 'rental_policy_external_hold_required',
        'hold_verification_method' => 'rental_policy_hold_verification_method',
        'hold_verification_note' => 'rental_policy_hold_verification_note',
        'buyer_postpay_allowed' => 'rental_policy_buyer_postpay_allowed',
        'agent_portal_postpay_allowed' => 'rental_policy_agent_portal_postpay_allowed',
        'portal_venue_postpay_allowed' => 'rental_policy_portal_venue_postpay_allowed',
        'agent_portal_self_attestation_allowed' => 'rental_policy_agent_portal_self_attestation_allowed',
        'allows_hold_extension' => 'rental_policy_allows_hold_extension',
        'maximum_hold_extension_minutes' => 'rental_policy_maximum_hold_extension_minutes',
        'requires_payment' => 'rental_policy_requires_payment',
        'payment_window_minutes' => 'rental_policy_payment_window_minutes',
        'quote_validity_minutes' => 'rental_policy_quote_validity_minutes',
        'cancellation_before_minutes' => 'rental_policy_cancellation_before_minutes',
    ];

    // The form's existing sections define the allowed scope of a partial save.
    private const SECTIONS = [
        'access' => [
            'rental_policy_enabled', 'occupancy_requires_confirmation',
            'rental_policy_requires_payment', 'rental_policy_allows_whole',
            'rental_policy_allows_halves',
        ],
        'prices' => [
            'rental_policy_currency', 'rental_policy_whole_price_rub', 'rental_policy_half_price_rub',
        ],
        'limits' => [
            'rental_policy_time_step_minutes', 'rental_policy_minimum_duration_minutes',
            'rental_policy_maximum_duration_minutes', 'rental_policy_minimum_lead_time_minutes',
            'rental_policy_maximum_advance_days', 'rental_policy_quote_validity_minutes',
        ],
        'hold' => [
            'rental_policy_hold_duration_minutes',
            'rental_policy_allows_hold_extension', 'rental_policy_maximum_hold_extension_minutes',
            'rental_policy_cancellation_before_minutes',
        ],
        'settlement' => [
            'rental_policy_external_hold_required', 'rental_policy_hold_verification_method',
            'rental_policy_hold_verification_note', 'rental_policy_buyer_postpay_allowed',
            'rental_policy_agent_portal_postpay_allowed', 'rental_policy_portal_venue_postpay_allowed',
            'rental_policy_agent_portal_self_attestation_allowed',
        ],
    ];

    private const COURT_FIELDS = [
        'rental_policy_enabled' => ['rental_enabled', 'Онлайн-бронирование', 'bool'],
        'rental_policy_requires_payment' => ['requires_payment', 'Платная аренда', 'bool'],
        'rental_policy_allows_whole' => ['allows_whole', 'Аренда целиком', 'bool'],
        'rental_policy_allows_halves' => ['allows_halves', 'Аренда половин', 'bool'],
        'rental_policy_time_step_minutes' => ['time_step_minutes', 'Шаг аренды, мин', 'int'],
        'rental_policy_minimum_duration_minutes' => ['minimum_duration_minutes', 'Минимальная длительность, мин', 'int'],
        'rental_policy_maximum_duration_minutes' => ['maximum_duration_minutes', 'Максимальная длительность, мин', 'int'],
        'rental_policy_minimum_lead_time_minutes' => ['minimum_lead_time_minutes', 'Минимум до начала, мин', 'int'],
        'rental_policy_maximum_advance_days' => ['maximum_advance_days', 'Горизонт бронирования, дней', 'int'],
        'rental_policy_whole_price_rub' => ['whole_price_per_step_minor', 'Базовая цена целого зала за шаг', 'price'],
        'rental_policy_half_price_rub' => ['half_price_per_step_minor', 'Базовая цена половины за шаг', 'price'],
    ];

    private const DEFAULTS = [
        'is_enabled' => false,
        'allows_whole' => true,
        'allows_halves' => false,
        'minimum_duration_minutes' => 60,
        'maximum_duration_minutes' => 180,
        'time_step_minutes' => 30,
        'minimum_lead_time_minutes' => 120,
        'maximum_advance_days' => 90,
        'currency' => 'RUB',
        'hold_duration_minutes' => 30,
        'external_hold_required' => false,
        'hold_verification_method' => null,
        'hold_verification_note' => null,
        'buyer_postpay_allowed' => false,
        'agent_portal_postpay_allowed' => false,
        'portal_venue_postpay_allowed' => false,
        'agent_portal_self_attestation_allowed' => false,
        'allows_hold_extension' => false,
        'maximum_hold_extension_minutes' => null,
        'requires_payment' => false,
        'payment_window_minutes' => 30,
        'quote_validity_minutes' => 15,
        'cancellation_before_minutes' => null,
        'whole_price_per_step_minor' => 0,
        'half_price_per_step_minor' => null,
    ];

    public function canManage(Venue $venue): bool
    {
        $user = auth('web')->user();

        return $user instanceof User
            && app(VenueCommercialAccess::class)->allows(
                $user,
                $venue,
                VenuePermissionEnum::MANAGE_BOOKING_POLICY,
            );
    }

    public function description(Venue $venue): string
    {
        $policy = $this->activePolicy($venue);

        return $policy === null
            ? 'Условия аренды ещё не опубликованы. Заполните настройки, включите аренду и сохраните площадку — будет создана первая версия политики.'
            : 'Активная версия №'.$policy->version.'. Изменения условий публикуют новую версию; уже оформленные бронирования не переписываются.';
    }

    /** @return array<string, mixed> */
    public function fields(Venue $venue): array
    {
        if (! $this->canManage($venue)) {
            return [];
        }

        return $this->policyFields($venue, $this->activePolicy($venue));
    }

    private function policyFields(Venue $venue, ?VenueBookingPolicy $policy): array
    {
        $values = $policy?->only(array_keys(self::DEFAULTS)) ?? self::DEFAULTS;
        if ($policy === null) {
            $values['requires_payment'] = (bool) ($venue->requires_payment ?? false);
        }

        $fields = [];
        foreach (self::FIELDS as $source => $target) {
            $fields[$target] = $values[$source] ?? null;
        }

        $parser = app(MinorAmountParser::class);
        $currency = (string) ($values['currency'] ?? 'RUB');
        $fields['rental_policy_whole_price_rub'] = $parser->format(
            (int) ($values['whole_price_per_step_minor'] ?? 0), $currency,
        );
        $fields['rental_policy_half_price_rub'] = ($values['half_price_per_step_minor'] ?? null) === null
            ? null : $parser->format((int) $values['half_price_per_step_minor'], $currency);

        return $fields;
    }

    /** @return list<string> */
    public function sectionFields(string $section): array
    {
        if ($section === 'all') {
            return array_merge(...array_values(self::SECTIONS));
        }

        abort_unless(array_key_exists($section, self::SECTIONS), 422, 'Неизвестный раздел аренды.');

        return self::SECTIONS[$section];
    }

    /** @return array{version: ?int, fields: array<string, mixed>} */
    public function sectionState(Venue $venue): array
    {
        abort_unless(VenueResource::canEdit($venue) && $this->canManage($venue), 403);

        $policy = $this->activePolicy($venue);

        return [
            'version' => $policy?->version,
            'fields' => [...$this->policyFields($venue, $policy), 'occupancy_requires_confirmation' => (bool) $venue->occupancy_requires_confirmation],
        ];
    }

    /**
     * Explicit rental-only save. Never pass an incomplete venue form to the
     * general editor: address, schedule, cashback and other drafts are unrelated.
     *
     * @return array{version: ?int, fields: array<string, mixed>}
     */
    public function saveSection(Venue $venue, User $actor, string $section, array $data, ?int $expectedVersion, bool $expectedOccupancy, ?array $application = null): array
    {
        $allowed = $this->sectionFields($section);
        abort_unless((int) auth('web')->id() === (int) $actor->id && VenueResource::canEdit($venue) && $this->canManage($venue), 403);

        return DB::transaction(function () use ($venue, $actor, $allowed, $data, $expectedVersion, $expectedOccupancy, $application): array {
            $locked = Venue::query()->lockForUpdate()->findOrFail($venue->id);
            $state = $this->sectionState($locked);
            if ($state['version'] !== $expectedVersion || $state['fields']['occupancy_requires_confirmation'] !== $expectedOccupancy) {
                throw ValidationException::withMessages([
                    'data.rental_policy_enabled' => 'Условия аренды уже изменены. Обновите страницу перед повторным сохранением.',
                ]);
            }

            $patch = array_intersect_key($data, array_flip($allowed));
            $this->validateSectionPatch($patch);
            $policyPatch = array_diff_key($patch, ['occupancy_requires_confirmation' => true]);
            $stepChanged = (int) ($patch['rental_policy_time_step_minutes'] ?? $state['fields']['rental_policy_time_step_minutes'])
                !== (int) $state['fields']['rental_policy_time_step_minutes'];
            $courts = ($application !== null || $stepChanged) ? $locked->courts()->orderBy('id')->lockForUpdate()->get() : collect();
            $plans = [];
            if ($application !== null) {
                $preview = $this->buildCourtPreview($state, $patch, $courts);
                $selection = Validator::make($application, [
                    'court_ids' => ['required', 'array', 'min:1'],
                    'court_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
                    'token' => ['required', 'string', 'size:64'],
                ])->validate();
                $ids = array_map('intval', $selection['court_ids']);
                if ($ids === [] || ! hash_equals($preview['token'], (string) ($application['token'] ?? ''))
                    || array_diff($ids, array_column($preview['courts'], 'id')) !== []) {
                    throw ValidationException::withMessages([
                        'data.rental_policy_enabled' => 'Выберите залы и повторите предпросмотр: данные могли измениться.',
                    ]);
                }

                // Apply the selected overrides first, inside the SAME transaction.
                // The policy publisher then validates the resulting settings of
                // every court, including the ones excluded by the administrator.
                foreach ($preview['courts'] as $entry) {
                    if (! in_array($entry['id'], $ids, true)) {
                        continue;
                    }
                    $court = $courts->firstWhere('id', $entry['id']);
                    abort_unless(app(VenueCommercialAccess::class)->allowsForCourt($actor, $court, VenuePermissionEnum::MANAGE_BOOKING_POLICY), 403);
                    $plans[$entry['id']] = array_column($entry['changes'], 'after', 'field');
                }
            }
            if ($stepChanged) {
                $this->assertSafeStepChange($locked, $state['fields'], $patch, $courts, $plans);
            }
            foreach ($plans as $id => $values) {
                $courts->firstWhere('id', $id)->update($values);
            }
            // Reuse the canonical normalizer/publisher with the persisted
            // values of ALL other sections, not their unsaved form state.
            if ($policyPatch !== [] && ($state['version'] !== null || array_diff_assoc($policyPatch, $state['fields']) !== [])) {
                $this->save($locked, $actor, array_replace($state['fields'], $policyPatch), allowDisabledCreation: true, stepAlreadyChecked: true);
            }

            if (array_key_exists('occupancy_requires_confirmation', $patch)
                && (bool) $patch['occupancy_requires_confirmation'] !== $expectedOccupancy) {
                $locked->update(['occupancy_requires_confirmation' => (bool) $patch['occupancy_requires_confirmation']]);
            }

            return $this->sectionState($locked->refresh());
        });
    }

    /**
     * A stored tariff is priced per step. Do not silently reinterpret its
     * amount or skip rows on a different time grid. Require deliberate tariff
     * editing rather than guessing how to migrate imported/manual prices.
     */
    private function assertSafeStepChange(Venue $venue, array $old, array $patch, iterable $courts, array $plans): void
    {
        $oldStep = (int) $old['rental_policy_time_step_minutes'];
        $newStep = (int) $patch['rental_policy_time_step_minutes'];
        $error = static fn (string $message) => ValidationException::withMessages([
            'data.rental_policy_time_step_minutes' => $message,
        ]);

        if ($venue->scheduleSlotPrices()->exists() || $venue->calendarSlotPrices()->exists()) {
            throw $error('Нельзя изменить шаг площадки при существующей тарифной сетке. Сначала согласуйте изменение тарифов.');
        }

        foreach ($courts as $court) {
            $plan = $plans[$court->id] ?? [];
            $before = (int) ($court->time_step_minutes ?? $oldStep);
            $after = (int) ($plan['time_step_minutes'] ?? $court->time_step_minutes ?? $newStep);
            if ($before === $after) {
                continue;
            }
            if ($court->slotPrices()->exists() || $court->calendarSlotPrices()->exists()
                || DB::table('venue_court_manual_slot_prices')->where('venue_court_id', $court->id)->exists()) {
                throw $error('У зала «'.$court->name.'» есть индивидуальная тарифная сетка. Изменение шага требует отдельного согласования тарифов.');
            }
            foreach (['whole_price_per_step_minor', 'half_price_per_step_minor'] as $field) {
                if ($court->{$field} !== null && ! array_key_exists($field, $plan)) {
                    throw $error('У зала «'.$court->name.'» есть собственная цена за шаг. Задайте согласованную цену вместе с новым шагом.');
                }
            }
        }
    }

    /** Preview is read-only. The same plan is rebuilt under locks on submit. */
    public function previewCourts(Venue $venue, string $section, array $data, ?int $expectedVersion, bool $expectedOccupancy): array
    {
        $state = $this->sectionState($venue->refresh());
        if ($state['version'] !== $expectedVersion || $state['fields']['occupancy_requires_confirmation'] !== $expectedOccupancy) {
            throw ValidationException::withMessages([
                'data.rental_policy_enabled' => 'Условия аренды уже изменены. Обновите страницу.',
            ]);
        }
        $patch = array_intersect_key($data, array_flip($this->sectionFields($section)));
        $this->validateSectionPatch($patch);

        return $this->buildCourtPreview($state, $patch, $venue->courts()->orderBy('id')->get());
    }

    private function buildCourtPreview(array $state, array $patch, iterable $courts): array
    {
        $old = $state['fields'];
        $next = array_replace($old, $patch);
        $venueStep = (int) $next['rental_policy_time_step_minutes'];
        $currency = strtoupper((string) $next['rental_policy_currency']);
        $parser = app(MinorAmountParser::class);
        $changed = [];
        foreach (self::COURT_FIELDS as $input => [$field, $label, $type]) {
            if (! array_key_exists($input, $patch)) {
                continue;
            }
            if ($type === 'price') {
                // Prices are only explicitly applied from a paid policy; a
                // missing half tariff must not turn a court override into NULL.
                if (! $next['rental_policy_requires_payment'] || ! filled($next[$input])) {
                    continue;
                }
                try {
                    $target = $parser->parse((string) $next[$input], $currency);
                    $previous = filled($old[$input]) ? $parser->parse((string) $old[$input], (string) $old['rental_policy_currency']) : null;
                } catch (VenueBookingTransitionException $exception) {
                    throw ValidationException::withMessages(['data.'.$input => $exception->getMessage()]);
                }
            } else {
                $target = $type === 'bool' ? (bool) $next[$input] : (int) $next[$input];
                $previous = $type === 'bool' ? (bool) $old[$input] : (int) $old[$input];
            }
            if ($target !== $previous) {
                $changed[$field] = compact('target', 'label', 'type');
            }
        }

        $entries = [];
        foreach ($courts as $court) {
            $changes = [];
            $targetStep = (int) ($court->time_step_minutes ?? $venueStep);
            if ($court->time_step_minutes !== null && isset($changed['time_step_minutes'])) {
                $targetStep = $changed['time_step_minutes']['target'];
            }
            foreach ($changed as $field => $change) {
                $before = $court->{$field};
                // NULL is inheritance. Explicit false and 0 are overrides.
                if ($before === null || (in_array($field, ['allows_halves', 'half_price_per_step_minor'], true)
                    && ! $court->supports_halves)) {
                    continue;
                }
                $after = $change['target'];
                if ($change['type'] === 'price') {
                    if ($venueStep < 1 || $targetStep < $venueStep || $targetStep % $venueStep !== 0) {
                        throw ValidationException::withMessages(['data.rental_policy_time_step_minutes' => 'Неподходящий шаг аренды зала «'.$court->name.'».']);
                    }
                    $ratio = intdiv($targetStep, $venueStep);
                    if ($after > intdiv(PHP_INT_MAX, $ratio)) {
                        throw ValidationException::withMessages(['data.rental_policy_whole_price_rub' => 'Цена зала превышает допустимую сумму.']);
                    }
                    $after *= $ratio;
                }
                if ($before === $after) {
                    continue;
                }
                $format = static fn ($value) => match ($change['type']) {
                    'bool' => $value ? 'Да' : 'Нет',
                    'price' => $parser->format($value, $currency).' '.$currency,
                    default => (string) $value,
                };
                $changes[] = ['field' => $field, 'label' => $change['label'], 'before' => $before, 'after' => $after,
                    'before_label' => $format($before), 'after_label' => $format($after)];
            }
            if ($changes !== []) {
                $entries[] = ['id' => (int) $court->id, 'name' => $court->name, 'changes' => $changes];
            }
        }

        return [
            'courts' => $entries,
            'token' => hash('sha256', json_encode([$state, $patch, $entries], JSON_THROW_ON_ERROR)),
        ];
    }

    private function validateSectionPatch(array $patch): void
    {
        $rules = [];
        foreach ([
            'rental_policy_enabled', 'occupancy_requires_confirmation', 'rental_policy_requires_payment',
            'rental_policy_allows_whole', 'rental_policy_allows_halves', 'rental_policy_allows_hold_extension',
            'rental_policy_external_hold_required', 'rental_policy_buyer_postpay_allowed',
            'rental_policy_agent_portal_postpay_allowed', 'rental_policy_portal_venue_postpay_allowed',
            'rental_policy_agent_portal_self_attestation_allowed',
        ] as $field) {
            $rules['data.'.$field] = ['sometimes', 'required', 'boolean'];
        }

        foreach ([
            'rental_policy_time_step_minutes' => [5, 240],
            'rental_policy_minimum_duration_minutes' => [15, 1440],
            'rental_policy_maximum_duration_minutes' => [15, 1440],
            'rental_policy_minimum_lead_time_minutes' => [0, 525600],
            'rental_policy_maximum_advance_days' => [1, 730],
            'rental_policy_quote_validity_minutes' => [1, 120],
            'rental_policy_hold_duration_minutes' => [1, 1440],
        ] as $field => [$min, $max]) {
            $rules['data.'.$field] = ['sometimes', 'required', 'integer', "between:$min,$max"];
        }
        foreach ([
            'rental_policy_maximum_hold_extension_minutes' => [1, 1440],
            'rental_policy_cancellation_before_minutes' => [0, 525600],
        ] as $field => [$min, $max]) {
            $rules['data.'.$field] = ['sometimes', 'nullable', 'integer', "between:$min,$max"];
        }

        $rules['data.rental_policy_currency'] = ['sometimes', 'required', 'string', 'regex:/^[A-Za-z]{3}$/D'];
        foreach (['rental_policy_whole_price_rub', 'rental_policy_half_price_rub'] as $field) {
            $rules['data.'.$field] = ['sometimes', 'nullable', 'regex:/^\d+(?:[.,]\d{1,3})?$/D'];
        }
        $rules['data.rental_policy_hold_verification_method'] = ['sometimes', 'nullable', 'in:phone,messenger,provider,contract,other'];
        $rules['data.rental_policy_hold_verification_note'] = ['sometimes', 'nullable', 'string', 'max:2000'];

        Validator::make(['data' => $patch], $rules)->validate();
    }

    /**
     * Part of the existing Filament venue save transaction. Ignore forms that
     * have no rental fields, and do not publish an empty policy on unrelated edits.
     *
     * @param array<string, mixed> $data
     */
    public function save(Venue $venue, User $actor, array $data, bool $allowDisabledCreation = false, bool $stepAlreadyChecked = false): void
    {
        if (! array_key_exists('rental_policy_enabled', $data)) {
            return;
        }

        abort_unless($this->canManage($venue), 403);

        $current = $this->activePolicy($venue);
        if ($current === null && ! $allowDisabledCreation && ! (bool) $data['rental_policy_enabled']) {
            return;
        }

        $values = [];
        foreach (self::FIELDS as $source => $target) {
            $values[$source] = $data[$target] ?? self::DEFAULTS[$source];
        }

        foreach ([
            'is_enabled', 'allows_whole', 'allows_halves', 'allows_hold_extension',
            'requires_payment', 'external_hold_required', 'buyer_postpay_allowed',
            'agent_portal_postpay_allowed', 'portal_venue_postpay_allowed',
            'agent_portal_self_attestation_allowed',
        ] as $key) {
            $values[$key] = filter_var($values[$key], FILTER_VALIDATE_BOOLEAN);
        }

        foreach ([
            'minimum_duration_minutes', 'maximum_duration_minutes', 'time_step_minutes',
            'minimum_lead_time_minutes', 'maximum_advance_days', 'hold_duration_minutes',
            'quote_validity_minutes',
        ] as $key) {
            $values[$key] = (int) $values[$key];
        }

        foreach (['payment_window_minutes', 'maximum_hold_extension_minutes', 'cancellation_before_minutes'] as $key) {
            $values[$key] = $values[$key] === null || $values[$key] === ''
                ? null : (int) $values[$key];
        }

        $values['currency'] = strtoupper(trim((string) $values['currency']));
        $values['hold_verification_method'] = filled($values['hold_verification_method'])
            ? (string) $values['hold_verification_method'] : null;
        $values['hold_verification_note'] = filled($values['hold_verification_note'])
            ? trim((string) $values['hold_verification_note']) : null;
        if (! $values['requires_payment']) {
            $values['whole_price_per_step_minor'] = 0;
            // Existing free policies may store 0 rather than NULL; preserve
            // the snapshot and avoid publishing a new version on an unrelated edit.
            $values['half_price_per_step_minor'] = $current?->half_price_per_step_minor === 0 ? 0 : null;
            $values['payment_window_minutes'] = null;
        } else {
            $parser = app(MinorAmountParser::class);
            foreach ([
                'whole_price_per_step_minor' => 'rental_policy_whole_price_rub',
                'half_price_per_step_minor' => 'rental_policy_half_price_rub',
            ] as $field => $input) {
                $raw = trim((string) ($data[$input] ?? ''));
                if ($raw === '' && $field === 'half_price_per_step_minor') {
                    $values[$field] = null;
                    continue;
                }

                try {
                    $values[$field] = $parser->parse($raw, $values['currency']);
                } catch (VenueBookingTransitionException $exception) {
                    throw ValidationException::withMessages([
                        'data.'.$input => $exception->getMessage(),
                    ]);
                }
            }

            $values['payment_window_minutes'] = $values['hold_duration_minutes'];
        }

        if (! $values['allows_hold_extension']) {
            $values['maximum_hold_extension_minutes'] = null;
        } else {
            $values['maximum_hold_extension_minutes'] ??= 30;
        }

        if ($current !== null && $this->unchanged($current, $values)) {
            return;
        }

        // The regular venue Save also runs inside the existing venue lock.
        // Partial saves have already checked the complete selected court plan.
        if (! $stepAlreadyChecked && $current !== null && $current->time_step_minutes !== $values['time_step_minutes']) {
            $this->assertSafeStepChange($venue, $this->policyFields($venue, $current), [
                'rental_policy_time_step_minutes' => $values['time_step_minutes'],
            ], $venue->courts()->orderBy('id')->lockForUpdate()->get(), []);
        }

        try {
            app(PublishVenueBookingPolicyHandler::class)->handle($venue, $actor, $values);
        } catch (FeatureDisabledException) {
            // Rental activation is separately controlled by deployment flags.
            // An administrator should see a form error, not a Livewire 500.
            throw ValidationException::withMessages([
                'data.rental_policy_enabled' => 'Функция аренды отключена в настройках окружения. Включение аренды требует разрешения администратора.',
            ]);
        } catch (VenueBookingPolicyException $exception) {
            throw ValidationException::withMessages([
                'data.rental_policy_enabled' => $exception->getMessage(),
            ]);
        }
    }

    /** @param array<string, mixed> $values */
    private function unchanged(VenueBookingPolicy $policy, array $values): bool
    {
        foreach ($values as $key => $value) {
            // The legacy duration is derived on the next real publication;
            // it alone must not create a new policy on an unchanged save.
            if ($key !== 'payment_window_minutes' && $policy->{$key} !== $value) {
                return false;
            }
        }

        return true;
    }

    private function activePolicy(Venue $venue): ?VenueBookingPolicy
    {
        return VenueBookingPolicy::query()
            ->where('venue_id', $venue->id)
            ->where('active_marker', true)
            ->first();
    }
}
