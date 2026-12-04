<?php

namespace App\Modules\Identity\Presentation\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

final class RestoreAccountController extends Controller
{
    // Keep the legacy routes for older clients, but never send a code or
    // restore an account through an unauthenticated public endpoint.
    public function requestCode(): JsonResponse
    {
        return $this->unavailable();
    }

    public function confirm(): JsonResponse
    {
        return $this->unavailable();
    }

    private function unavailable(): JsonResponse
    {
        return response()->json([
            'message' => 'Самостоятельное восстановление аккаунта недоступно.',
        ], 410);
    }
}
