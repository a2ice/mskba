<?php

namespace App\Modules\Identity\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AccountInterfaceSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        return ThemeResolver::page('account.interface-settings', [
            'user' => $request->user()->canonical(),
        ]);
    }

    public function update(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'show_help_launcher' => ['required', 'boolean'],
        ]);

        $request->user()->canonical()->forceFill([
            'show_help_launcher' => (bool) $data['show_help_launcher'],
        ])->save();

        if ($request->expectsJson()) {
            return response()->json(['show_help_launcher' => (bool) $data['show_help_launcher']]);
        }

        return redirect()->route('account.settings.interface')
            ->with('status', 'Настройки интерфейса сохранены.');
    }
}
