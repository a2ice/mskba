@props(['peer', 'incoming' => false])
<div class="invitation-peer">
    <span class="invitation-peer__avatar" aria-hidden="true">
        @if($peer['avatar_url'])<img src="{{ $peer['avatar_url'] }}" alt="" loading="lazy">@else<svg viewBox="0 0 24 24"><use href="#user"/></svg>@endif
    </span>
    <div class="invitation-peer__info">
        @unless($peer['name'] === 'Получатель ещё не определён')<small class="muted">{{ $incoming ? 'Отправитель' : 'Получатель' }}:</small>@endunless
        @if($peer['url'])<a href="{{ $peer['url'] }}">{{ $peer['name'] }}</a>@else<strong>{{ $peer['name'] }}</strong>@endif
        @if($peer['nickname'] && $peer['nickname'] !== $peer['name'])<small class="muted">{{ '@'.$peer['nickname'] }}</small>@endif
    </div>
</div>
