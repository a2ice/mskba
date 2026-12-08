<?php

namespace App\Modules\Event\Presentation\Http\Controllers;

use App\Modules\Event\Application\Services\EventParticipationInvoiceService;
use App\Modules\Event\Domain\Enums\EventParticipationInvoiceStatusEnum as Status;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\EventParticipationInvoice;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class EventParticipationInvoiceController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(
        private readonly EventParticipationInvoiceService $invoices,
        private readonly CurrentActorResolver $actors,
    ) {}

    public function index(Request $request, string $event): Response
    {
        [$record, $actor, $user] = $this->context($request, $event);
        $manage = $actor !== null && $this->invoices->canManage($record, $actor);
        $query = EventParticipationInvoice::query()->where('event_id', $record->id);
        if (! $manage) {
            $query->whereIn('payer_user_id', $user->identityIds());
            abort_unless((clone $query)->exists(), 404);
        }
        $summary = [
            'paid' => (int) (clone $query)->where('status', Status::PAID->value)->sum('amount_minor'),
            'outstanding' => (int) (clone $query)->where('status', Status::ISSUED->value)->sum('amount_minor'),
        ];
        $summary['issued'] = $summary['paid'] + $summary['outstanding'];
        $invoices = $query->with('payer')->latest('id')->paginate(30);
        $candidates = collect();
        if ($manage && $record->is_paid && (int) $record->participant_cost_minor > 0
            && in_array($record->status, [EventStatusEnum::PUBLISHED, EventStatusEnum::COMPLETED], true)) {
            $existing = EventParticipationInvoice::query()->where('event_id', $record->id)
                ->whereIn('status', [Status::ISSUED->value, Status::PAID->value])->pluck('payer_user_id')->all();
            $candidates = $record->participants()->occupiesPlayerSpot()
                ->where('confirmation_version', $record->participation_confirmation_version)
                ->with('user')->get()->map(fn ($participant) => $participant->user?->canonical())
                ->filter(fn (?User $payer) => $payer !== null && $payer->isConfirmed() && ! $payer->trashed()
                    && ! $payer->isBlocked() && ! $payer->isAnonymized()
                    && ! array_intersect($payer->identityIds(), $existing))
                ->unique('id')->values();
        }

        return response()->view('events.participation-invoices', [
            'event' => $record, 'manage' => $manage, 'invoices' => $invoices, 'candidates' => $candidates, 'summary' => $summary,
        ])->withHeaders(self::HEADERS);
    }

    public function store(Request $request, string $event): RedirectResponse
    {
        [$record, $actor] = $this->context($request, $event);
        abort_unless($actor !== null && $this->invoices->canManage($record, $actor), 403);
        $data = $request->validate(['payer_user_id' => ['required', 'integer', 'min:1']]);
        $this->invoices->issue($record, $actor, User::query()->findOrFail($data['payer_user_id']));

        return redirect()->route('events.participation-invoices.index', $record->routeIdentifier())
            ->with('status', 'Счёт выставлен.')->withHeaders(self::HEADERS);
    }

    public function settle(Request $request, string $event, string $invoice): RedirectResponse
    {
        [$record, $actor] = $this->context($request, $event);
        abort_unless($actor !== null && $this->invoices->canManage($record, $actor), 403);
        $data = $request->validate([
            'decision' => ['required', 'in:paid,void'],
            'note' => ['nullable', 'required_if:decision,void', 'string', 'max:500'],
            'received' => ['required_if:decision,paid', 'accepted_if:decision,paid'],
        ]);
        $this->invoices->settle($record, $actor, $invoice, Status::from($data['decision']), $data['note'] ?? null);

        return redirect()->route('events.participation-invoices.index', $record->routeIdentifier())
            ->with('status', 'Статус счёта обновлён.')->withHeaders(self::HEADERS);
    }

    private function context(Request $request, string $identifier): array
    {
        $user = $request->user()?->canonical();
        abort_unless($user !== null && $user->isConfirmed() && ! $user->isBlocked()
            && ! $user->trashed() && ! $user->isAnonymized(), 403);
        $event = Event::query()->whereRouteIdentifier($identifier)->firstOrFail();

        return [$event, $this->actors->resolveForRequest($request), $user];
    }
}
