<?php

namespace App\Modules\VenueIntegration\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\VenueIntegration\Domain\Models\VenueIntegrationSource;
use App\Modules\VenueIntegration\Infrastructure\Adapters\CampusReadOnlyAdapter;
use App\Modules\VenueIntegration\Infrastructure\Adapters\FindSportReadOnlyAdapter;
use RuntimeException;

/** Resolve only reviewed, explicitly supported provider identities. */
final class ScheduleProvider
{
    public static function campusIdentity(string $url, string $id): bool
    {
        return (bool) preg_match('~^https://sportcampus\.ru/[a-zA-Z0-9_-]+_booking(?:_[a-zA-Z0-9-]+)?/?$~D', $url)
            && (bool) preg_match('~^[1-9][0-9]{0,8}$~D', $id);
    }

    public static function name(VenueIntegrationSource $source): ?string
    {
        if ($source->adapter_key === 'api'
            && preg_match('~^https://findsport\.ru/playground/[1-9][0-9]*/?$~iD', (string) $source->endpoint_url)) {
            return 'FindSport';
        }

        return $source->adapter_key === 'campus'
            && self::campusIdentity((string) $source->endpoint_url, (string) $source->external_id)
            ? 'Campus' : null;
    }

    public static function matches(VenueIntegrationSource $source): bool
    {
        return self::name($source) === 'Campus' || FindSportSourceIdentity::matches($source);
    }

    public static function nativeEnabled(VenueIntegrationSource $source): bool
    {
        return self::matches($source) && match (self::name($source)) {
            'FindSport' => (bool) config('venue_integrations.apply_findsport_native_enabled', false),
            'Campus' => (bool) config('venue_integrations.apply_campus_native_enabled', false),
            default => false,
        };
    }

    public static function previewEnabled(VenueIntegrationSource $source): bool
    {
        return match (self::name($source)) {
            'FindSport' => (bool) config('venue_integrations.findsport_preview_enabled', false),
            'Campus' => (bool) config('venue_integrations.campus_preview_enabled', false),
            default => false,
        };
    }

    public static function anyPreviewEnabled(): bool
    {
        return config('venue_integrations.findsport_preview_enabled', false)
            || config('venue_integrations.campus_preview_enabled', false);
    }

    public static function anyRefreshEnabled(): bool
    {
        return (config('venue_integrations.findsport_preview_enabled', false)
                && config('venue_integrations.apply_findsport_native_enabled', false))
            || (config('venue_integrations.campus_preview_enabled', false)
                && config('venue_integrations.apply_campus_native_enabled', false));
    }

    public static function refreshKey(VenueIntegrationSource $source, string $kind): string
    {
        return 'venue-integration:'.strtolower(self::name($source) ?? 'unknown').':refresh-'.$kind.':'.$source->id;
    }

    public function readFromPublicSchedule(VenueIntegrationSource $source): array
    {
        return match (self::name($source)) {
            'FindSport' => app(FindSportReadOnlyAdapter::class)->readFromPublicSchedule($source),
            'Campus' => app(CampusReadOnlyAdapter::class)->readFromPublicSchedule($source),
            default => throw new RuntimeException('Источник расписания не поддерживается.'),
        };
    }

    public function preview(VenueIntegrationSource $source, User $actor): array
    {
        return match (self::name($source)) {
            'FindSport' => app(FindSportReadOnlyAdapter::class)->preview($source, $actor),
            'Campus' => app(CampusReadOnlyAdapter::class)->preview($source, $actor),
            default => throw new RuntimeException('Источник расписания не поддерживается. Проверьте адаптер, URL и ID.'),
        };
    }
}
