<?php

namespace App\Modules\VenueIntegration\Infrastructure\Adapters;

use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\VenueIntegration\Application\Services\VenueIntegrationManager;
use App\Modules\VenueIntegration\Application\Services\ScheduleProvider;
use App\Modules\VenueIntegration\Domain\Models\VenueIntegrationSource;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Bounded, GET-only Campus adapter. Never creates a reservation or payment. */
final readonly class CampusReadOnlyAdapter
{
    private const PAGE_HOST = 'sportcampus.ru';
    private const API_HOST = 'campus-crm.beinteam.ru';

    public function __construct(private CampusScheduleParser $parser) {}

    public function preview(VenueIntegrationSource $source, User $actor): array
    {
        app(VenueIntegrationManager::class)->requirePermission(
            $actor, Permission::BACKOFFICE_VENUE_INTEGRATIONS_EXECUTE,
        );

        return $this->read($source, $actor);
    }

    public function readFromPublicSchedule(VenueIntegrationSource $source): array
    {
        if (! config('venue_integrations.public_schedule_refresh_enabled', false)
            || ! ScheduleProvider::nativeEnabled($source)
            || ! $source->enabled || ! $source->integration?->enabled) {
            throw new RuntimeException('Автоматическое обновление Campus отключено.');
        }

        return $this->read($source, null);
    }

    private function read(VenueIntegrationSource $source, ?User $actor): array
    {
        if (! config('venue_integrations.campus_preview_enabled', false)) {
            throw new RuntimeException('Получение данных Campus отключено конфигурацией сервера.');
        }

        if ($source->adapter_key !== 'campus'
            || $source->integration?->mode !== 'test'
            || ! in_array($source->permission_status, ['testing_only', 'mskba_allowed'], true)
            || (app()->isProduction() && $source->permission_status !== 'mskba_allowed')
            || blank($source->permission_reference) || ! $source->access_reviewed_at
            || $source->courtMappings()->count() !== 1
            || ! in_array('availability', $source->capabilities ?? [], true)
            || ! in_array('pricing', $source->capabilities ?? [], true)) {
            throw new RuntimeException('Campus: требуется разрешённый тестовый источник с одним залом.');
        }

        $url = (string) $source->endpoint_url;
        $expectedId = (string) $source->external_id;
        if (! ScheduleProvider::campusIdentity($url, $expectedId)) {
            throw new RuntimeException('Campus: укажите страницу бронирования и проверенный ID зала.');
        }

        $courtId = $source->courtMappings()->value('venue_court_id');
        $today = CarbonImmutable::now('Europe/Moscow')->startOfDay();
        $identity = hash('sha256', implode('|', [$source->id, $source->version, $url, $expectedId, $today->toDateString()]));
        $cacheKey = "venue-integration:campus:preview:{$identity}";
        if (is_array($cached = Cache::get($cacheKey))) {
            return $cached;
        }
        if (! Cache::add("venue-integration:campus:throttle:{$source->id}", true, now()->addMinute())) {
            throw new RuntimeException('Campus: повторная проверка ограничена одной минутой.');
        }

        $page = $this->http(self::PAGE_HOST)->get($url);
        if ($page->status() !== 200 || strlen($page->body()) > 2_000_000) {
            throw new RuntimeException('Campus: недопустимый ответ страницы бронирования.');
        }
        $calendar = $this->parser->identify($page->body());
        if ((string) $calendar['place_id'] !== $expectedId) {
            throw new RuntimeException('Campus: ID страницы не совпадает с настроенным ID зала.');
        }

        // Reconstruct from a verified numeric ID, never execute a provider URL.
        $schedule = $this->http(self::API_HOST)->get(
            'https://'.self::API_HOST."/api/places/{$expectedId}/booking-slots",
            [
                'date_from' => $today->toIso8601String(),
                'date_to' => $today->addDays(7)->toIso8601String(),
            ],
        );
        if ($schedule->status() !== 200 || strlen($schedule->body()) > 500_000) {
            throw new RuntimeException('Campus: недопустимый ответ API расписания.');
        }

        $result = $this->parser->parse($schedule->body(), $calendar['place_id'], $today, $calendar['minimum_minutes']);
        $result['source_id'] = $source->id;
        $latest = $source->fresh(['integration']);
        if ($latest === null || $latest->version !== $source->version
            || $latest->integration?->version !== $source->integration?->version
            || (int) $latest->courtMappings()->value('venue_court_id') !== (int) $courtId) {
            throw new RuntimeException('Campus: источник изменился во время получения расписания.');
        }
        $result['venue_court_id'] = $courtId;
        $result['observed_at'] = now()->toIso8601String();

        DB::table('venue_integration_audit_events')->insert([
            'venue_integration_id' => $source->venue_integration_id,
            'venue_integration_source_id' => $source->id,
            'actor_user_id' => $actor?->id,
            'action' => 'source.read_only_preview',
            'changes' => json_encode([
                'provider' => 'Campus',
                'external_id' => $expectedId,
                'days' => count($result['days']),
                'slots' => array_sum(array_column($result['days'], 'slot_count')),
            ], JSON_THROW_ON_ERROR),
            'metadata' => json_encode(['execution' => $actor === null ? 'public_read_only' : 'manual_test_read_only'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
        Cache::put($cacheKey, $result, now()->addMinutes(2));

        return $result;
    }

    private function http(string $host): PendingRequest
    {
        if (! in_array($host, [self::PAGE_HOST, self::API_HOST], true)
            || ! defined('CURLOPT_RESOLVE') || ! defined('FILTER_FLAG_GLOBAL_RANGE')) {
            throw new RuntimeException('Campus: защищённый HTTP-клиент недоступен.');
        }
        $records = dns_get_record($host, DNS_A);
        $addresses = is_array($records) ? array_column($records, 'ip') : [];
        if ($addresses === []) {
            throw new RuntimeException('Campus: публичный IP не найден.');
        }
        foreach ($addresses as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                throw new RuntimeException('Campus: DNS вернул непубличный IP.');
            }
        }

        return Http::withOptions([
            'allow_redirects' => false,
            'proxy' => '',
            'curl' => [CURLOPT_RESOLVE => ["{$host}:443:{$addresses[0]}"]],
        ])->timeout(10)->connectTimeout(5)->withHeaders([
            'Accept' => 'text/html, application/json',
            'User-Agent' => 'MSKBA-ReadOnly-Integration-Test/1.0',
        ]);
    }
}
