<?php

namespace App\Modules\Event\Presentation\Http\Controllers;

use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum as Permission;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Telegram\Application\UseCases\PrepareTelegramEventPublicationsHandler;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class EventPublicationController
{
    public function show(Request $request, string $event, CurrentActorResolver $actors, EventManagementAccess $access): Response
    {
        $actor = $actors->resolveForRequest($request) ?? abort(403);
        $item = Event::query()->whereRouteIdentifier($event)->firstOrFail();
        abort_unless($access->allows($item, $actor, Permission::MANAGE_TELEGRAM_PUBLICATIONS), 403);
        abort_if($item->isPreparationDraft(), 404);

        return ThemeResolver::page('events.publications', ['event' => $item])
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function update(Request $request, string $event, CurrentActorResolver $actors, EventManagementAccess $access,
        PrepareTelegramEventPublicationsHandler $publications): RedirectResponse
    {
        $actor = $actors->resolveForRequest($request) ?? abort(403);
        $reference = Event::query()->whereRouteIdentifier($event)->firstOrFail();
        abort_unless($access->allows($reference, $actor, Permission::MANAGE_TELEGRAM_PUBLICATIONS), 403);
        abort_if($reference->isPreparationDraft(), 404);
        $data = $request->validate([
            'telegram_chat_ids' => ['sometimes', 'array', 'min:1', 'max:50'],
            'telegram_chat_ids.*' => ['integer', 'distinct', Rule::exists('telegram_chats', 'id')->where('is_active', true)->where('publishes_events', true)],
            'telegram_publication_mode' => ['sometimes', Rule::in(['card', 'card_with_poll'])],
            'telegram_publication_actions' => ['sometimes', 'array', 'max:50'],
            'telegram_publication_actions.*' => ['nullable', Rule::in(PrepareTelegramEventPublicationsHandler::ACTIONS)],
        ]);

        try {
            $item = DB::transaction(function () use ($event, $actor, $access, $publications, $data): Event {
                $item = Event::query()->whereRouteIdentifier($event)->lockForUpdate()->firstOrFail();
                abort_unless($access->allows($item, $actor, Permission::MANAGE_TELEGRAM_PUBLICATIONS), 403);
                abort_if($item->isPreparationDraft(), 404);
                $ids = $data['telegram_chat_ids'] ?? [];
                $actions = array_filter($data['telegram_publication_actions'] ?? []);
                if ($ids === [] && $actions === []) {
                    throw new InvalidArgumentException('Выберите группу для публикации или действие.');
                }
                if ($ids !== []) {
                    if ($item->status !== EventStatusEnum::PUBLISHED || $item->visibility !== EventVisibilityEnum::PUBLIC
                        || ! $item->starts_at?->isFuture() || $item->isClosed()) {
                        throw new InvalidArgumentException('Публиковать можно только открытое предстоящее мероприятие с установленным временем.');
                    }
                    $publications->handle($item, $ids, $data['telegram_publication_mode'] ?? 'card');
                }
                $publications->queueActions($item, $actions);
                return $item;
            }, 3);
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        event(new EventChanged($item->id));
        return redirect()->route('events.publications.show', $item->routeIdentifier())
            ->with('status', 'Запрос на публикацию принят. Статус обновится после обработки Telegram.');
    }
}
