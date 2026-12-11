<?php

namespace Tests\Feature\Identity;

use PHPUnit\Framework\TestCase;

final class MskbaAppPlayerGenerationPendingBalanceContractTest extends TestCase
{
    public function test_reserving_last_available_generation_does_not_show_insufficient_funds_until_terminal_result(): void
    {
        $client = file_get_contents(__DIR__.'/../../../resources/themes/mskba_app/js/player-profile-workspace.js');

        // Check affordability BEFORE the paid mutation, without re-quoting
        // immediately after its pending response reserves the entire balance.
        self::assertStringContainsString("const quote = await refreshOffer();", $client);
        self::assertStringContainsString("if (!quote || !quote.can_generate", $client);
        self::assertStringContainsString("reservationPending = true;", $client);
        self::assertStringContainsString("terminalResultReceived = await pollGeneration(", $client);
        self::assertStringNotContainsString(
            "await refreshOffer().catch(() => {});\n                await pollGeneration(",
            $client,
        );
        self::assertStringContainsString(
            "if (!reservationPending || terminalResultReceived)",
            $client,
        );
        self::assertStringContainsString("error.generationTerminal === true", $client);
        self::assertStringContainsString("return false;", $client);
        self::assertStringContainsString("canGenerate = false;", $client);
        self::assertStringContainsString("setGenerationBusy(false);", $client);
    }

}
