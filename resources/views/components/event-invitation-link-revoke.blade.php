    <form method="POST" action="{{ route('events.participation-invitations.links.revoke', [$event->routeIdentifier(),$recordKind,$recordId]) }}" class="event-invite-link-revoke" data-invite-revoke>
        @csrf
        <button class="button secondary" type="submit">Отозвать</button>
    </form>
