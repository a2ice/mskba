<?php

namespace App\Presentation\Navigation\Menus;

use App\Modules\Contract\Application\Services\EntityContractManager;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum as Scope;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum as Permission;
use App\Modules\Event\Domain\Models\Event;
use App\Presentation\Navigation\MenuHandler;

final class EventShowSubmenu implements MenuHandler
{
    public function items(): array
    {
        $identifier = request()->route('event');
        $viewer = request()->user();
        if (! is_string($identifier) || $viewer === null) {
            return [];
        }
        $event = Event::query()->whereRouteIdentifier($identifier)->first();
        if ($event === null || $event->isPreparationDraft()) {
            return [];
        }

        $permissions = app(EntityContractManager::class)->effectivePermissions($viewer, Scope::EVENT, $event->id);
        if (! in_array(Permission::MANAGE_TELEGRAM_PUBLICATIONS->value, $permissions, true)) {
            return [];
        }

        return [
            ['label' => 'Мероприятие', 'url' => route('events.show', $event->routeIdentifier()),
                'visible' => true, 'active' => request()->routeIs('events.show')],
            ['label' => 'Публикации', 'url' => route('events.publications.show', $event->routeIdentifier()),
                'visible' => true, 'active' => request()->routeIs('events.publications.*')],
        ];
    }
}
