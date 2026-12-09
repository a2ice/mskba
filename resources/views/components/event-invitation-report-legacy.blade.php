@php
    $legacyWall = app(\App\Modules\Social\Application\Services\SocialWallService::class);
    $legacyToken = request()->session()->get('account_invitation_token');
    $legacyScoped = app(\App\Modules\Invitation\Application\Services\InvitationDiscussionAccess::class)
        ->allows($event, auth()->user(), $legacyInvitationContext ?? null, is_string($legacyToken) ? $legacyToken : null);
@endphp
@if($event->hasEnded() && ($legacyWall->canViewEvent($event, auth()->user()) || $legacyScoped))
    <section class="event-card" id="event-report" data-invitation-report-readonly>
        <h2>Как это было</h2>
        @include('components.event-report-materials', [
            'finished'=>true, 'reportReadOnly'=>true,
            'reportMedia'=>$event->media()->whereIn('collection',['event_results','event_report_media'])->orderBy('sort_order')->get(),
            'reportMediaRouteParams'=>$legacyScoped ? ['invitation_context'=>$legacyInvitationContext] : [],
        ])
        <h3>Комментарии</h3>
        <ol class="venue-play-dialog__messages">
            @forelse($legacyWall->latestForEvent($event, 50, report:true) as $entry)
                @php($message = $legacyWall->present($entry))
                <li><strong>{{ $message['actor'] }}</strong> <time>{{ $message['date'] }}</time><p>{{ $message['text'] }}</p></li>
            @empty
                <li>Комментариев пока нет</li>
            @endforelse
        </ol>
    </section>
@endif
