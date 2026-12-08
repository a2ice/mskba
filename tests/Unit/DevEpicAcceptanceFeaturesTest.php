<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class DevEpicAcceptanceFeaturesTest extends TestCase
{
    private const FLAGS = [
        'EVENT_ATTENDANCE_INVITATIONS', 'EVENT_PARTICIPATION_INVITATIONS',
        'GROUP_INVITATION_WORKSPACE', 'SECTION_TRAINEE_INVITATIONS',
        'PERSONAL_FRIEND_INVITATIONS', 'CONNECTIONS_WORKSPACE',
        'DIRECTED_TRUST_PRIVACY', 'INVITATION_CONTEXT_DIALOGS',
        'INVITATION_MOBILE_API', 'INVITATION_MINI_APP',
        'EVENT_INVITATION_TRUST_RECORDING', 'HISTORICAL_GAME_CORRECTIONS',
        'VENUE_RENTAL_SPECIAL_TERMS', 'VENUE_RENTAL_EXTERNAL_HOLDS',
        'VENUE_RENTAL_INVOICES', 'VENUE_RENTAL_FLOW', 'VENUE_RENTAL_COORDINATION',
        'VENUE_RENTAL_EXTERNAL_PAYMENT', 'VENUE_RENTAL_ATTENDANCE_V2',
        'VENUE_RENTAL_CONVERSATIONS', 'VENUE_RENTAL_PRIVATE_CONVERSATIONS',
        'VENUE_RENTAL_BOOKING_EVENTS', 'VENUE_RENTAL_CONTRIBUTIONS',
        'VENUE_RENTAL_PORTAL', 'VENUE_RENTAL_PAYMENT_PORT',
    ];

    public function test_dev_acceptance_enables_all_epic_flags_even_with_stale_individual_false_values(): void
    {
        $flags = $this->loadFlags('staging', 'https://dev.mskba.ru');
        self::assertCount(25, $flags);
        self::assertSame(array_fill(0, 25, true), array_values($flags));
    }

    public function test_dev_acceptance_does_not_override_production_testing_or_other_hosts(): void
    {
        foreach ([
            ['production', 'https://mskba.ru'],
            ['production', 'https://dev.mskba.ru'],
            ['testing', 'https://dev.mskba.ru'],
            ['staging', 'https://mskba.ru'],
            ['staging', 'https://dev.mskba.ru.example.com'],
        ] as [$environment, $url]) {
            $flags = $this->loadFlags($environment, $url);
            self::assertCount(25, $flags);
            self::assertSame(array_fill(0, 25, false), array_values($flags));
        }
    }

    public function test_dev_acceptance_override_can_be_disabled(): void
    {
        $flags = $this->loadFlags('staging', 'https://dev.mskba.ru', false);
        self::assertSame(array_fill(0, 25, false), array_values($flags));
    }

    /** @return array<string,bool> */
    private function loadFlags(string $environment, string $url, bool $acceptance = true): array
    {
        $env = [
            'APP_ENV' => $environment,
            'APP_URL' => $url,
            'FEATURE_DEV_EPIC_ACCEPTANCE' => $acceptance ? 'true' : 'false',
        ];
        foreach (self::FLAGS as $flag) {
            $env['FEATURE_'.$flag] = 'false';
        }

        // Separate process: Laravel's immutable environment and the cached
        // application config in the parent test cannot affect this result.
        $process = new Process([
            PHP_BINARY, '-r',
            'require "vendor/autoload.php"; $config = require "config/features.php"; echo json_encode(array_merge($config["invitations"], $config["venue_rental"]), JSON_THROW_ON_ERROR);',
        ], dirname(__DIR__, 2), $env);
        $process->mustRun();

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }
}
