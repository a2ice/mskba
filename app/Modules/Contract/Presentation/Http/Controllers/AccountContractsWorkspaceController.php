<?php

namespace App\Modules\Contract\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Contract\Application\Services\AccountContractsWorkspace;
use App\Modules\Contract\Application\Services\VenueContractCardStatus;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Identity\Application\Services\AccountCheckForPresentationService;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Application\Services\AccountAgentAgreements;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class AccountContractsWorkspaceController extends Controller
{
    public function index(
        Request $request,
        AccountCheckForPresentationService $check,
        AccountContractsWorkspace $workspace,
        AccountAgentAgreements $agentAgreements,
    ): Response {
        $unified = app(ThemeResolver::class)->active() === 'mskba_app';
        $statuses = $unified ? array_keys(AccountContractsWorkspace::unifiedStatuses()) : array_column(ContractStatusEnum::cases(), 'value');
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(array_column(ContractMembershipScopeTypeEnum::cases(), 'value'))],
            'status' => ['nullable', Rule::in($statuses)],
        ]);
        if ($unified && ! empty($filters['type']) && $filters['type'] !== 'venue'
            && ! empty($filters['status']) && AccountContractsWorkspace::unifiedStatuses()[$filters['status']]['venue_only']) {
            unset($filters['status']);
        }
        try {
            $user = $check->handle($request->user());
        } catch (\Exception $e) {
            abort(in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 500, $e->getMessage());
        }

        if ($unified) {
            return ThemeResolver::page('account.contracts', [
                ...$workspace->unifiedContracts($user, $filters),
                'agentAgreements' => $agentAgreements->forRecipient($user),
                'filters' => $filters,
            ])->header('Cache-Control', 'private, no-store');
        }

        return ThemeResolver::page('account.contracts', [
            'contracts' => $workspace->contracts($user, $filters),
            'agentAgreements' => $agentAgreements->forRecipient($user),
            'filters' => $filters,
            'contractTypes' => ContractMembershipScopeTypeEnum::cases(),
            'contractStatuses' => ContractStatusEnum::cases(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function venues(
        Request $request,
        AccountCheckForPresentationService $check,
        AccountContractsWorkspace $workspace,
    ): Response|\Illuminate\Http\RedirectResponse {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in([...array_column(VenueContractCardStatus::cases(), 'value'), 'none'])],
            'specialization' => ['nullable', Rule::in(array_column(VenueTypeEnum::cases(), 'value'))],
        ]);
        try {
            $user = $check->handle($request->user());
        } catch (\Exception $e) {
            abort(in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 500, $e->getMessage());
        }

        // In the current theme all saved collection links lead to the single
        // contract list. Keep the historical workspace only in the legacy theme.
        if (app(ThemeResolver::class)->active() === 'mskba_app') {
            $available = array_column($workspace->unifiedContracts($user, [])['contractTypes'], 'value');
            $type = in_array('venue', $available, true) ? 'venue'
                : (in_array('venue_court', $available, true) ? 'venue_court' : null);
            $status = $filters['status'] ?? null;
            if ($status === 'none' || ($type !== 'venue' && $status !== null
                && AccountContractsWorkspace::unifiedStatuses()[$status]['venue_only'])) {
                $status = null;
            }

            return redirect()->route('account.contracts', array_filter(compact('type', 'status')))
                ->header('Cache-Control', 'private, no-store');
        }

        return ThemeResolver::page('account.venues', [
            'venues' => $workspace->venues($user, $filters),
            'filters' => $filters,
            'specializations' => VenueTypeEnum::cases(),
            'venueContractStatuses' => VenueContractCardStatus::cases(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
