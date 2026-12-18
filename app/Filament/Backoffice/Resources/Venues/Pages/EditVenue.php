<?php

namespace App\Filament\Backoffice\Resources\Venues\Pages;

use App\Filament\Backoffice\Resources\Venues\VenueBackofficeEditor;
use App\Filament\Backoffice\Resources\Venues\Support\VenueRentalPolicyEditor;
use App\Filament\Backoffice\Resources\Venues\VenueResource;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\VenueIntegrationsRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\VenueIntegrationSourcesRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\VenueIntegrationAuditRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\VenueRentalBookingsRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\VenueRentalInterestsRelationManager;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Identity\Domain\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Schemas\Components\Livewire as LivewireSchema;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

final class EditVenue extends EditRecord
{
    protected static string $resource = VenueResource::class;

    #[Locked]
    public ?array $rentalSectionState = null;

    #[Locked]
    public array $rentalCourtPreview = [];

    /** Request-local memo: all actions can ask for their reason repeatedly. */
    private array $rentalApplyReasons = [];

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Venue $venue */
        $venue = $this->getRecord();

        $data = array_replace($data, app(VenueBackofficeEditor::class)->fields($venue));
        $this->rememberRentalSectionState($venue);

        return array_replace($data, $this->rentalSectionState['fields'] ?? []);
    }

    private function rememberRentalSectionState(Venue $venue): void
    {
        $editor = app(VenueRentalPolicyEditor::class);
        $this->rentalSectionState = VenueResource::canEdit($venue) && $editor->canManage($venue)
            ? $editor->sectionState($venue) : null;
    }

    public function rentalCourtApplyReason(string $section): ?string
    {
        if ($this->rentalSectionState === null) {
            return 'Недостаточно прав для изменения условий аренды.';
        }

        $editor = app(VenueRentalPolicyEditor::class);
        $before = $this->rentalSectionState;
        $data = array_intersect_key($this->data ?? [], array_flip($editor->sectionFields($section)));
        $key = hash('sha256', serialize([$section, $before, $data]));
        if (array_key_exists($key, $this->rentalApplyReasons)) {
            return $this->rentalApplyReasons[$key];
        }

        try {
            $preview = $editor->previewCourts($this->getRecord(), $section, $data,
                $before['version'], $before['fields']['occupancy_requires_confirmation']);
            $reason = $preview['courts'] === [] ? 'Изменений не обнаружено' : null;
        } catch (ValidationException $exception) {
            $reason = collect($exception->errors())->flatten()->first() ?: 'Проверьте параметры аренды.';
        }

        return $this->rentalApplyReasons[$key] = $reason;
    }

    public function prepareRentalCourtPreview(string $section): array
    {
        /** @var Venue $venue */
        $venue = $this->getRecord();
        abort_unless($this->rentalSectionState !== null && VenueResource::canEdit($venue), 403);
        $before = $this->rentalSectionState;
        $this->rentalCourtPreview = [];
        try {
            $preview = app(VenueRentalPolicyEditor::class)->previewCourts($venue, $section, $this->data ?? [],
                $before['version'], $before['fields']['occupancy_requires_confirmation']);
        } catch (ValidationException $exception) {
            $this->onValidationError($exception);

            throw $exception;
        }

        $this->rentalCourtPreview = ['section' => $section, ...$preview];

        return ['court_ids' => array_column($preview['courts'], 'id')];
    }

    public function applyRentalCourts(string $section, array $courtIds): void
    {
        abort_unless(($this->rentalCourtPreview['section'] ?? null) === $section, 422);
        $this->saveRentalSection($section, [
            'court_ids' => $courtIds,
            'token' => $this->rentalCourtPreview['token'],
        ]);
        $this->rentalCourtPreview = [];
    }

    public function hasRentalCourtSelection(): bool
    {
        $index = array_key_last($this->mountedActions);

        return $index !== null && ! empty($this->mountedActions[$index]['data']['court_ids']);
    }

    public function saveRentalSection(string $section, ?array $application = null): void
    {
        /** @var Venue $venue */
        $venue = $this->getRecord();
        $actor = auth('web')->user();
        $editor = app(VenueRentalPolicyEditor::class);
        abort_unless($actor instanceof User && $this->rentalSectionState !== null
            && VenueResource::canEdit($venue) && $editor->canManage($venue), 403);

        $before = $this->rentalSectionState;
        $allowed = $editor->sectionFields($section);

        try {
            // Validate and save the selected fields only. Calling getState()
            // on the whole form would validate/dehydrate unrelated drafts.
            $saved = $editor->saveSection($venue, $actor, $section, $this->data ?? [],
                $before['version'], $before['fields']['occupancy_requires_confirmation'], $application);
        } catch (ValidationException $exception) {
            $this->onValidationError($exception);

            throw $exception;
        }

        // Reconcile saved values without filling the whole form. A field in
        // another section is updated only if its draft has not been edited.
        foreach ($saved['fields'] as $field => $value) {
            if (in_array($field, $allowed, true)
                || (array_key_exists($field, $this->data ?? [])
                    && $this->data[$field] === ($before['fields'][$field] ?? null))) {
                $this->data[$field] = $value;
            }
        }
        $this->rentalSectionState = $saved;
        $venue->refresh();

        \Filament\Notifications\Notification::make()->success()
            ->title($section === 'all' ? 'Настройки аренды сохранены' : 'Раздел аренды сохранён')
            ->send();
    }

    /**
     * Show errors for other tabs as well, rather than making Create/Save
     * appear to do nothing when the invalid field is not currently visible.
     */
    protected function onValidationError(\Illuminate\Validation\ValidationException $exception): void
    {
        $message = collect($exception->errors())->flatten()->first();

        \Filament\Notifications\Notification::make()
            ->warning()
            ->title('Не удалось сохранить площадку')
            ->body(is_string($message) && $message !== '' ? $message : 'Проверьте поля на всех вкладках.')
            ->persistent()
            ->send();
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Venue $record */
        try {
            $saved = app(VenueBackofficeEditor::class)->save($data, $record, $this->rentalSectionState);
            $this->rememberRentalSectionState($saved);

            return $saved;
        } catch (ValidationException $exception) {
            // Domain-level validation runs after Filament's form validation.
            // Convert it to the same actionable UI error as CreateVenue.
            $this->onValidationError($exception);

            throw $exception;
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('preview')->label('Предпросмотр')
                ->icon('heroicon-o-eye')
                ->url(fn (): string => route('venues.show', ['alias' => $this->getRecord()->routeIdentifier(), 'backoffice_preview' => 1]))
                ->openUrlInNewTab(),
            ...\App\Filament\Backoffice\Resources\Venues\Support\VenueConfigurationArchiveActions::make($this->getRecord()),
            DeleteAction::make(),
        ];
    }

    /**
     * Native Filament relation groups usually stack their relation managers.
     * Our venue editor already combines relation-manager tabs with the form,
     * so the three integration managers are nested inside ONE top-level tab.
     *
     * Reuse their existing Livewire components, permissions and table actions;
     * don't create duplicate forms or a new backoffice controller.
     */
    #[Unexposed]
    public function getRelationManagerTabComponent(string | int $key): ?Tab
    {
        $group = $this->getCachedRelationManagers()[$key] ?? null;

        if (! ($group instanceof RelationGroup) || ! in_array($group->getLabel(), ['Интеграции', 'Заявки', 'Контракты'], true)) {
            return parent::getRelationManagerTabComponent($key);
        }

        $isIntegration = $group->getLabel() === 'Интеграции';
        $isContracts = $group->getLabel() === 'Контракты';
        $group->ownerRecord($this->getRecord())->pageClass(static::class);

        return $group->getTabComponent()
            ->schema(fn (): array => [
                Tabs::make($isContracts ? 'Разделы контрактов' : ($isIntegration ? 'Разделы интеграции' : 'Разделы заявок'))
                    ->key($isContracts ? 'venueContractSections' : ($isIntegration ? 'venueIntegrationSections' : 'venueRentalRequestsSections'))
                    ->persistTabInQueryString($isContracts ? 'contract-section' : ($isIntegration ? 'integration-section' : 'requests-section'))
                    ->tabs(collect($group->getManagers())->map(function (string $manager): Tab {
                        [$label, $icon] = match ($manager) {
                            VenueIntegrationsRelationManager::class => ['Настройки', 'heroicon-o-cog-6-tooth'],
                            VenueIntegrationSourcesRelationManager::class => ['Источники и залы', 'heroicon-o-circle-stack'],
                            VenueIntegrationAuditRelationManager::class => ['Журнал изменений', 'heroicon-o-clock'],
                            VenueRentalBookingsRelationManager::class => ['Заявки', 'heroicon-o-document-text'],
                            VenueRentalInterestsRelationManager::class => ['Предзаявки', 'heroicon-o-chat-bubble-left-right'],
                            default => [$manager::getTitle($this->getRecord(), static::class), 'heroicon-o-list-bullet'],
                        };

                        return Tab::make($label)
                            ->icon($icon)
                            ->schema([
                                LivewireSchema::make($manager, [
                                    ...$this->getRelationManagerLivewireData(),
                                    ...$manager::getDefaultProperties(),
                                ])->key('venue-rental-section-'.class_basename($manager)),
                            ]);
                    })->values()->all()),
            ]);
    }

    public function getContentTabLabel(): ?string
    {
        return 'Площадка';
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }
}
