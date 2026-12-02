{{-- Isolated specimen, synthetic data only. No account routes or production actions. --}}
@php
    $fixture = [
        'sender' => 'Алексей',
        'title' => 'Вечерняя игра в баскетбол',
        'date' => '12 декабря, 19:00–21:00 (МСК)',
        'venue' => 'Спортивный зал',
        'description' => 'Дружеская игра, средний уровень. Участие бесплатное.',
        'supports_maybe' => true,
        'creates_mutual_trust' => true,
    ];
@endphp
<style>{!! file_get_contents(resource_path('views/ui-studio/cases/invitation-entry.css')) !!}</style>
@include('ui-studio.cases.invitation-entry-content', ['fixture' => $fixture, 'initialState' => $state ?? 'guest'])
<script>{!! file_get_contents(resource_path('views/ui-studio/cases/invitation-entry.js')) !!}</script>
