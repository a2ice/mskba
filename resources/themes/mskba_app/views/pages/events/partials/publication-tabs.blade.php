@php($items = app(\App\Presentation\Navigation\Menus\EventShowSubmenu::class)->items())
@if($items !== [])
    <nav class="app-community-tabs" aria-label="Мероприятие">
        @foreach($items as $item)
            <a href="{{ $item['url'] }}" @if($item['active']) aria-current="page" @endif>{{ $item['label'] }}</a>
        @endforeach
    </nav>
@endif
