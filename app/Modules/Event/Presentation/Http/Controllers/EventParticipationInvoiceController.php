<?php

namespace App\Modules\Event\Presentation\Http\Controllers;

use App\Modules\Event\Application\Services\EventParticipationInvoiceService;
use App\Modules\Event\Application\Services\EventParticipationInvoiceComposer;
use App\Modules\Event\Domain\Models\EventParticipationInvoiceTemplate;
use App\Modules\Event\Domain\Enums\EventParticipationInvoiceStatusEnum as Status;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\EventParticipationInvoice;
use App\Modules\Event\Domain\Models\EventParticipationInvoiceAdjustment as Adjustment;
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
        $adjustmentQuery = Adjustment::query()->where('event_id', $record->id);
        if (! $manage) {
            $adjustmentQuery->whereIn('payer_user_id',$user->identityIds());
        }
        $summary['paid'] += (int) (clone $adjustmentQuery)->where('status','settled')->sum('delta_minor');
        $summary['additional_due'] = (int) (clone $adjustmentQuery)->where('status','pending')->where('delta_minor','>',0)->sum('delta_minor');
        $summary['refund_pending'] = -(int) (clone $adjustmentQuery)->where('status','pending')->where('delta_minor','<',0)->sum('delta_minor');
        $summary['outstanding'] += $summary['additional_due'];
        $summary['issued'] = $summary['paid'] + $summary['outstanding'] - $summary['refund_pending'];
        $invoices = $query->with('payer')->latest('id')->paginate(30)->withQueryString();
        $adjustments = $adjustmentQuery->with('payer')->latest('id')->paginate(20,['*'],'adjustment_page')->withQueryString();
        $candidates = $manage ? $this->invoices->recipients($record) : collect();
        $templates = $manage ? EventParticipationInvoiceTemplate::query()
            ->whereIn('owner_user_id', $user->identityIds())->orderBy('name')->get() : collect();
        $selectedTemplate = $templates->firstWhere('id', $request->integer('template'));
        $template = $selectedTemplate === null ? EventParticipationInvoiceComposer::defaults()
            : $selectedTemplate->only(['title', 'description', 'payment_instructions']);
        $overview = $manage ? $this->invoices->overview($record) : null;
        $canRecalculate = $manage && $this->invoices->canRecalculate($record);
        $mode = match ($request->query('mode')) {
            'recalculate' => $canRecalculate ? 'recalculate' : 'issue',
            'reissue' => 'reissue',
            default => 'issue',
        };
        $onlyPayer = $request->integer('payer');
        $editPlan = null;
        if ($manage && $request->boolean('edit_preview')) {
            $saved = $request->session()->get('event_invoice_batch_preview');
            if (is_array($saved) && $saved['expires'] >= now()->timestamp
                && $saved['plan']['event_id'] === $record->id && $saved['plan']['actor_user_id'] === $user->id) {
                $editPlan = $saved['plan'];
                $template = $editPlan['template'];
                $mode = $editPlan['mode'];
            }
        }
        return response()->view('events.participation-invoices', [
            'event' => $record, 'manage' => $manage, 'invoices' => $invoices, 'candidates' => $candidates, 'summary' => $summary,
            'overview' => $overview, 'templates' => $templates, 'template' => $template, 'selectedTemplate' => $selectedTemplate,
            'mode' => $mode, 'onlyPayer' => $onlyPayer, 'editPlan' => $editPlan,
            'adjustments' => $adjustments, 'canRecalculate' => $canRecalculate,
            'allocation' => $mode === 'recalculate' && $candidates->isNotEmpty() ? $this->invoices->allocation($record) : null,
        ])->withHeaders(self::HEADERS);
    }

    public function preview(Request $request, string $event): Response
    {
        [$record, $actor] = $this->context($request, $event);
        abort_unless($actor !== null && $this->invoices->canManage($record, $actor), 403);
        $data = $request->validate([
            ...EventParticipationInvoiceComposer::rules(),
            'payer_ids' => ['required', 'array', 'min:1', 'max:500'],
            'payer_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'mode' => ['required', 'in:issue,reissue,recalculate'],
            'cancel_previous' => ['nullable', 'boolean'],
            'save_name' => ['nullable', 'string', 'max:120'],
        ]);
        $name = trim((string) ($data['save_name'] ?? ''));
        $plan = $this->invoices->previewBatch($record, $actor, $data['payer_ids'],
            array_intersect_key($data, EventParticipationInvoiceComposer::rules()), $data['mode'],
            $request->boolean('cancel_previous'), $name !== '' ? $name : null);
        $key = bin2hex(random_bytes(24));
        // A single short-lived server-side preview. It is not a bearer grant.
        $request->session()->put('event_invoice_batch_preview', ['key' => $key, 'expires' => now()->addMinutes(15)->timestamp, 'plan' => $plan]);

        return response()->view('events.participation-invoice-preview', [
            'event' => $record, 'plan' => $plan, 'previewKey' => $key,
        ])->withHeaders(self::HEADERS);
    }

    public function apply(Request $request, string $event): RedirectResponse
    {
        [$record, $actor] = $this->context($request, $event);
        abort_unless($actor !== null && $this->invoices->canManage($record, $actor), 403);
        $data = $request->validate(['preview_key' => ['required', 'regex:/^[a-f0-9]{48}$/D']]);
        $preview = $request->session()->get('event_invoice_batch_preview');
        abort_unless(is_array($preview) && $preview['expires'] >= now()->timestamp
            && hash_equals($preview['key'], $data['preview_key']), 409, 'Предпросмотр устарел.');
        $result = $this->invoices->applyBatch($record, $actor, $preview['plan']);
        $request->session()->forget('event_invoice_batch_preview');

        $message = sprintf('Выставлено: %d. Заменено: %d. Пропущено: %d.',
            $result['issued'], $result['replaced'], $result['skipped']);
        if (isset($result['adjusted'])) {
            $message .= sprintf(' Доплат/возвратов: %d. Отменено корректировок: %d.', $result['adjusted'],$result['adjustments_voided']);
        }

        return redirect()->route('events.participation-invoices.index', $record->routeIdentifier())
            ->with('status', $message)->withHeaders(self::HEADERS);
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

    public function settleAdjustment(Request $request, string $event, string $adjustment): RedirectResponse
    {
        [$record,$actor] = $this->context($request,$event);
        abort_unless($actor !== null && $this->invoices->canManage($record,$actor),403);
        $data = $request->validate([
            'decision'=>['required','in:settled,void'],
            'note'=>['required','string','max:500'],
            'confirmed'=>['required_if:decision,settled','accepted_if:decision,settled'],
        ]);
        $this->invoices->settleAdjustment($record,$actor,$adjustment,$data['decision'],$data['note']);

        return redirect()->route('events.participation-invoices.index',$record->routeIdentifier())
            ->with('status','Статус корректировки обновлён.')->withHeaders(self::HEADERS);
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
