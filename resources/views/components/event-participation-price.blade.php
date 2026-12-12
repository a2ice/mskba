@if($pricingEvent->is_paid && $pricingEvent->participant_cost_minor !== null)
    <div class="event-participation-price" style="display:flex;align-items:center;flex-wrap:wrap;gap:6px;position:relative;width:100%" data-event-participation-price>
        <strong>@unless($compactPrice ?? false)Стоимость участия: @endunless{{ number_format($pricingEvent->participant_cost_minor / 100, $pricingEvent->participant_cost_minor % 100 === 0 ? 0 : 2, ',', ' ') }} руб.</strong>
        @php
            $costComment = $pricingEvent->cost_comment;
            if ($pricingEvent->participant_cost_auto) {
                $defaultCostComment = \App\Modules\Event\Application\Services\EventParticipationPricing::DEFAULT_COMMENT;
                $customCostComment = filled($costComment) && $costComment !== $defaultCostComment ? $costComment : null;
                $costComment = $pricingEvent->hasEnded() ? $customCostComment
                    : \App\Modules\Event\Application\Services\EventParticipationPricing::PRELIMINARY_HINT
                        . ($customCostComment !== null ? "\n\n".$customCostComment : '');
            }
        @endphp
        @include('components.event-comment-tooltip', ['commentText' => $costComment, 'commentLabel' => 'Комментарий к стоимости участия', 'deferredTooltip' => $compactPrice ?? false])
    </div>
@endif
@if(!($compactPrice ?? false) && !empty($pricingEvent->cost_inclusions))
    <div class="field-group" data-event-cost-inclusions>
        <strong>{{ $pricingEvent->hasEnded() ? 'Что входило в оплату' : 'Что входит в оплату' }}</strong>
        <ul style="margin:4px 0 0;padding-inline-start:20px">
            @foreach(\App\Modules\Event\Application\Services\EventParticipationPricing::INCLUSION_LABELS as $key => $label)
                @if(isset($pricingEvent->cost_inclusions[$key]))
                    @php($item = $pricingEvent->cost_inclusions[$key])
                    <li>{{ $key === 'custom' ? $item['title'] : $label }}@if(isset($item['comment']) && $item['comment'] !== '') — {{ $item['comment'] }}@endif</li>
                @endif
            @endforeach
        </ul>
    </div>
@endif
