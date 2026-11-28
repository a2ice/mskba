<nav class="event-draft-nav" aria-label="Разделы настройки мероприятия" data-draft-nav>
    @foreach(['base'=>'Основное','schedule'=>'Место и время','participants'=>'Участники','pricing'=>'Стоимость','rental'=>'Аренда','settings'=>'Настройки'] as $key=>$label)
        <a href="#event-draft-{{ $key }}" data-draft-nav-target="{{ $key }}" @if($loop->first) aria-current="location" @endif>{{ $label }}</a>
    @endforeach
</nav>
