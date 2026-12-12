@php
    $audienceMembers = isset($audienceRoster)
        ? collect($audienceRoster['members'])->filter(fn ($member) => $member['status'] !== 'left' || $member['organizer'])->values()
        : collect();
    $audienceTotal = isset($audienceRoster) ? $audienceMembers->count() : $audienceCount;
    $audienceWord = $audienceTotal % 100 >= 11 && $audienceTotal % 100 <= 14
        ? 'участников' : match ($audienceTotal % 10) {1 => 'участник', 2, 3, 4 => 'участника', default => 'участников'};
@endphp
<div class="app-venue-interest-summary__profiles app-event-audience">
    <div class="app-venue-interest-summary__avatars" data-event-audience-avatars aria-hidden="true">
        @foreach($audienceMembers->take($audienceAvatarLimit ?? 7) as $member)
            <span class="app-venue-interest-summary__avatar" data-status="{{ $member['status'] }}" title="{{ $member['name'] }}">
                @if($member['avatar_url'])
                    <img loading="lazy" src="{{ $member['avatar_url'] }}" alt="">
                @else
                    <svg aria-hidden="true" viewBox="0 0 24 24"><use href="#user"/></svg>
                @endif
            </span>
        @endforeach
    </div>
    <a class="app-event-audience-count" href="{{ $audienceHref }}" data-event-audience-count>{{ $audienceTotal }} {{ $audienceWord }}</a>
</div>
