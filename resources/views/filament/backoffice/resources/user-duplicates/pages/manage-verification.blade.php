<x-filament-panels::page>
    @php($candidate = $this->candidate())
    @php($check = $this->verification())
    <x-filament::section heading="Кандидат №{{ $candidate->id }}">
        <p>Проверка владения необязательна. Решение об объединении принимается отдельно.</p>
        <x-filament::button tag="a" color="gray" :href="\App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource::getUrl('index')">К списку дублей</x-filament::button>
    </x-filament::section>
    @if($check)
        <div class="grid gap-4 lg:grid-cols-2" wire:ignore>
            @foreach($this->dialogs() as $thread)
                <x-filament::section :heading="\App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource::label(\App\Modules\Identity\Domain\Models\User::find($thread->type === 'duplicate_primary' ? $check->primary_user_id : $check->source_user_id), $thread->type === 'duplicate_primary' ? $check->primary_user_id : $check->source_user_id)">
                    <x-duplicate-verification-chat :thread="$thread"/>
                </x-filament::section>
            @endforeach
        </div>
    @else
        <p>Проверка ещё не запрошена.</p>
    @endif
    @unless(app()->runningUnitTests())
        @vite('resources/js/duplicate-verification-chat.js')
    @endunless
</x-filament-panels::page>
