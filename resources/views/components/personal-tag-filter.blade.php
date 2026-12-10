@auth
    @if(isset($personalTagFilter) && $personalTagFilter->available())
        <details class="app-catalog-advanced personal-tag-filter" data-personal-tag-filter @if($personalTagFilter->active()) open @endif>
            <summary>Мои теги@if($personalTagFilter->active()) ({{ count($personalTagFilter->ids) }})@endif</summary>
            <div class="app-catalog-advanced__fields mskba-scroll" data-personal-tag-options>
                @forelse($personalTagFilter->options() as $tag)
                    <label class="check-label">
                        <input type="checkbox" name="personal_tag_ids[]" value="{{ $tag['id'] }}" @checked(in_array($tag['id'], $personalTagFilter->ids, true))>
                        <span>{{ $tag['name'] }}</span>
                    </label>
                @empty
                    <span class="muted">У тебя пока нет тегов.</span>
                @endforelse
            </div>
        </details>
    @endif
@endauth
