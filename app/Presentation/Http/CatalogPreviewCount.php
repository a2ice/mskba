<?php

namespace App\Presentation\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CatalogPreviewCount
{
    public static function requested(Request $request): bool
    {
        return $request->query('fragment') === 'count' && $request->expectsJson();
    }

    public static function response(int $total): JsonResponse
    {
        return response()->json(['total' => $total])
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }
}
