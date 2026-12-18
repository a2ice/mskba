@php
    $conversationGroups = app(\App\Modules\Notification\Presentation\Presenters\ConversationGroupPresenter::class)
        ->groups(collect($conversationCards));
    $hasActiveConversation = collect($conversationCards)->contains(
        fn (array $item): bool => (string) $item['id'] === (string) $activeConversationId
    );
@endphp
@forelse ($conversationGroups as $group)
    @php
        $hasActive = $group['items']->contains(fn (array $item): bool => (string) $item['id'] === (string) $activeConversationId);
    @endphp
    <details class="app-messages__rail-group" data-conversation-group="{{ $group['key'] }}"
             data-group-active="{{ $hasActive ? 'true' : 'false' }}"
             @if ($hasActive || (! $hasActiveConversation && $loop->first)) open @endif>
        <summary class="app-messages__rail-group-summary">
            <span class="app-messages__rail-group-label">{{ $group['label'] }} <span class="app-messages__group-count">{{ $group['items']->count() }}</span></span>
            @if ($group['unread_count'] > 0)
                <span class="app-messages__unread" aria-label="Непрочитанных сообщений в группе: {{ $group['unread_count'] }}">{{ $group['unread_count'] > 99 ? '99+' : $group['unread_count'] }}</span>
            @endif
            <span class="app-messages__group-chevron" aria-hidden="true"></span>
        </summary>
        <div class="app-messages__rail-group-items">
@foreach(app(\App\Modules\Notification\Presentation\Presenters\ConversationGroupPresenter::class)->rentalBlocks($group['items']) as $block)
                @if($block['nested'])
                    <details class="app-messages__rail-group" data-rental-group="{{ $block['key'] }}" @if($block['items']->contains(fn ($item) => (string) $item['id'] === (string) $activeConversationId)) open @endif>
                        <summary class="app-messages__rail-group-summary" title="{{ $block['title'] }}">
                            <span class="app-messages__rail-group-label" style="min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">{{ $block['title'] }}</span>
                            @if($block['unread_count'] > 0)<span class="app-messages__unread">{{ $block['unread_count'] > 99 ? '99+' : $block['unread_count'] }}</span>@endif
                            <span class="app-messages__group-chevron" aria-hidden="true"></span>
                        </summary>
                        <div class="app-messages__rail-group-items">
                @endif
                @foreach($block['items'] as $conversation)
    <a href="{{ $conversation['url'] }}"
       class="app-messages__rail-item{{ (string) $activeConversationId === (string) $conversation['id'] ? ' is-active' : '' }}"
       @if ((string) $activeConversationId === (string) $conversation['id']) aria-current="page" @endif
       data-rail-conversation="{{ $conversation['id'] }}">
        <span class="app-messages__rail-heading">
            <strong>{{ $conversation['name'] }}</strong>
            @if ($conversation['unread_count'] > 0)
                <span class="app-messages__unread" aria-label="Непрочитанных: {{ $conversation['unread_count'] }}">{{ $conversation['unread_count'] > 99 ? '99+' : $conversation['unread_count'] }}</span>
            @endif
        </span>
        <span class="app-messages__rail-excerpt">{{ \Illuminate\Support\Str::limit($conversation['preview'], 72) }}</span>
        @if ($conversation['date'])
            <time datetime="{{ $conversation['date']->toIso8601String() }}">{{ \App\Support\PublicDate::label($conversation['date'], ' H:i', true) }}</time>
        @endif
    </a>
@endforeach
                @if($block['nested'])</div></details>@endif
            @endforeach
        </div>
    </details>
@empty
    <p class="app-messages__rail-empty">Других диалогов пока нет.</p>
@endforelse
