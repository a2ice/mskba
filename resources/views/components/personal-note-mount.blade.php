@auth
    @if((int) $noteId > 0)
        <div @class(['venue-catalog-card-icons__group' => $noteGroup ?? false, 'personal-note-card-mount' => ($noteMode ?? 'card') === 'card' && !($noteGroup ?? false)]) data-personal-note-mount data-note-type="{{ $noteType }}" data-note-id="{{ (int) $noteId }}" data-note-title="{{ $noteTitle }}" data-note-mode="{{ $noteMode ?? 'card' }}" @if(($noteMode ?? 'card') === 'section') id="personal-notes" @endif></div>
    @endif
@endauth
