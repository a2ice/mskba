{{-- Fixture only: no product accounts, persistence, or network requests. --}}
@php
    $studio = true;
    $event = new \App\Modules\Event\Domain\Models\Event(['title'=>'Вечерняя тренировка']);
    $event->setRelation('organizerActor', null);
    $candidates = collect([101=>'Алексей',102=>'Иван',103=>'Антон'])->map(function ($name, $id) {
        $user = new class extends \App\Modules\Identity\Domain\Models\User {
            public function identityIds(): array { return [$this->id]; }
        };
        $user->forceFill(['id'=>$id, 'nickname'=>$name]);
        return $user;
    })->values();
    $mode = $state === 'reissue' ? 'reissue' : 'issue';
    $onlyPayer = 0;
    $templates = collect();
    $selectedTemplate = null;
    $template = \App\Modules\Event\Application\Services\EventParticipationInvoiceComposer::defaults();
    $overview = ['invoices'=>collect([
        (object)['payer_user_id'=>102, 'status'=>\App\Modules\Event\Domain\Enums\EventParticipationInvoiceStatusEnum::ISSUED],
        (object)['payer_user_id'=>103, 'status'=>\App\Modules\Event\Domain\Enums\EventParticipationInvoiceStatusEnum::PAID],
    ])];
    $plan = ['save_name'=>'Тренировки', 'mode'=>'issue', 'rows'=>[
        ['payer_name'=>'Алексей','action'=>'issue','terms'=>['amount_minor'=>130000], 'document'=>[
            'title'=>'Счёт за участие: Вечерняя тренировка',
            'description'=>"Участник: Алексей\nДата: 12.12.2026 19:00\nМесто: Campus",
            'payment_instructions'=>'Согласуйте способ оплаты с организатором.',
        ]],
        ['payer_name'=>'Антон','action'=>'skip_paid'],
    ]];
    $previewKey = '';
@endphp
<main class="container app-account-section__inner" style="padding-block:24px">
    <h1>Счета за участие</h1>
    @if($state === 'preview')
        @include('events.partials.invoice-batch-preview')
    @else
        @include('events.partials.invoice-composer')
    @endif
</main>
<script>document.addEventListener('submit', event => event.preventDefault());</script>
