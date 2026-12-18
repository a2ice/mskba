@php
    $systemMessage = $message->type === 'system';
    $ownMessage = !$systemMessage && $message->authorActor?->user_id === $actor->user_id;
@endphp
<article class="app-messages__bubble {{ $systemMessage ? 'app-messages__bubble--system' : ($ownMessage ? 'app-messages__bubble--outgoing' : 'app-messages__bubble--incoming') }}"
         data-rental-message-id="{{ $message->id }}" data-rental-message-uuid="{{ $message->public_id }}"
         data-rental-at="{{ $message->created_at->toIso8601String() }}">
    <div class="app-messages__bubble-head">
        <strong>{{ $systemMessage ? 'Система MSKBA' : ($ownMessage ? 'Вы' : ($message->authorActor?->user?->username ?? 'Участник')) }}</strong>
    </div>
    @if($message->body !== null && $message->body !== '')
        <p class="app-messages__bubble-body">{{ $message->body }}</p>
    @endif
    @if($isPreRequest && $message->type === 'rental_info')
        @php($informationCard = app(\App\Modules\VenueBooking\Application\Services\VenueRentalInformation::class)->card($message, $pre, $actor))
        @include('partials.venues.rental-information-card')
    @endif
    @if($message->type === 'invoice')
        @php($invoiceCard = app(\App\Modules\VenueBooking\Application\Services\VenueRentalInvoiceCard::class)->forMessage($message, $actor))
        @include('theme::pages.account.partials.rental-invoice-chat-card')
    @endif
    @if($message->attachment_path !== null)
        <a class="app-messages__action" href="{{ $isPreRequest
            ? route('account.venue-pre-requests.download', [$pre, $message])
            : route('account.venue-bookings.conversation.attachment', [$booking, $message]) }}">
            Скачать: {{ $message->attachment_name }}
        </a>
    @endif
    <time class="app-messages__timestamp" datetime="{{ $message->created_at->toIso8601String() }}">
        {{ \App\Support\PublicDate::label($message->created_at, ' H:i') }}
    </time>
</article>
