<ul class="venue-public-representatives list-unstyled">
    @foreach($representatives as $representative)
        <li class="venue-public-representatives__person d-flex gap-2 align-items-center">
            <img class="venue-public-representatives__avatar rounded-circle" src="{{ $representative['avatar_url'] }}" width="44" height="44" alt="" loading="lazy">
            <div class="venue-public-representatives__identity">
                @if($representative['url'])
                    <a href="{{ $representative['url'] }}"><strong>{{ $representative['name'] }}</strong></a>
                @else
                    <strong>{{ $representative['name'] }}</strong>
                @endif
                @foreach($representative['roles'] as $role)
                    <div class="venue-public-representatives__role">{{ $role }}</div>
                @endforeach
                @if($representative['is_portal_manager'])
                    <div class="venue-public-representatives__role">Со стороны портала MSKBA</div>
                @endif
            </div>
        </li>
    @endforeach
</ul>
