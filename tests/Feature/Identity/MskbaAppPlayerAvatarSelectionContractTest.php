<?php

namespace Tests\Feature\Identity;

use PHPUnit\Framework\TestCase;

final class MskbaAppPlayerAvatarSelectionContractTest extends TestCase
{
    public function test_completed_generation_is_selected_for_preview_not_the_previous_avatar(): void
    {
        $js = file_get_contents(__DIR__.'/../../../resources/themes/mskba_app/js/player-profile-workspace.js');

        self::assertStringContainsString('selectedAvatarId = id;', $js);
        self::assertStringContainsString('await showExisting({generation_id:id, image_url:data.image_url});', $js);
        self::assertStringContainsString('if (preferredId && availableIds.has(preferredId))', $js);
        self::assertStringContainsString('selectedAvatarId = preferredId;', $js);
        self::assertStringContainsString('setImage(selected.image_url);', $js);
        self::assertStringContainsString('requestAnimationFrame(scrollToGeneratedAvatar);', $js);
        self::assertStringContainsString('requestAnimationFrame(scrollToGenerationError);', $js);
        self::assertStringContainsString('scrollToPlayerTarget(feedback)', $js);
        self::assertStringContainsString("data.status === 'failed'", $js);
        self::assertStringContainsString('const preferredUrl = ownImageUrl(preferredAvatar?.image_url);', $js);
    }

}
