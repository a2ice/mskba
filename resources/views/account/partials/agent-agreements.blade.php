@if($errors->any())
    <div role="alert">
        @foreach($errors->all() as $error)
            <p>{{ $error }}</p>
        @endforeach
    </div>
@endif
@if(isset($agentAgreements) && $agentAgreements->total() > 0)
    <section aria-labelledby="agent-agreements-heading">
        <h2 id="agent-agreements-heading">Агентские договоры</h2>
        <p class="account-contracts-workspace__count">Предложения и история агентских договоров (отдельно от фильтров контрактов)</p>
        <div class="account-contracts-workspace__cards">
            @foreach($agentAgreements as $agreement)
                @include('account.partials.agent-agreement-card', ['agreement' => $agreement, 'previewMode' => false])
            @endforeach
        </div>
        @if($agentAgreements->hasPages())
            <div class="account-contracts-workspace__pagination">{{ $agentAgreements->links() }}</div>
        @endif
    </section>
@endif
