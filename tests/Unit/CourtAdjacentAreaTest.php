<?php

namespace Tests\Unit;

use App\Modules\Venue\Application\Services\CourtAdjacentArea;
use PHPUnit\Framework\TestCase;

final class CourtAdjacentAreaTest extends TestCase
{
    public function test_default_projection_does_not_require_migration(): void
    {
        self::assertNull(CourtAdjacentArea::attributes(null, true));
        self::assertSame(['mode'=>'room','showOverview'=>false,'fence'=>false,'fenceOffset'=>4.0,'fenceHeight'=>2.5,'fencePosition'=>'front'], CourtAdjacentArea::scene(null, true));
        self::assertSame(['mode'=>'outdoor','showOverview'=>false,'fence'=>true,'fenceOffset'=>4.0,'fenceHeight'=>2.5,'fencePosition'=>'front'], CourtAdjacentArea::scene(null, false));
    }

    public function test_stored_data_and_view_projection_remain_distinct(): void
    {
        $raw=['mode'=>'outdoor','show_overview'=>'1','fence_enabled'=>'1','fence_offset_meters'=>'6.5','fence_height_meters'=>'2.2','fence_position'=>'left'];
        $stored=CourtAdjacentArea::attributes($raw, true);
        self::assertSame(['mode'=>'outdoor','show_overview'=>true,'fence_enabled'=>true,'fence_offset_meters'=>6.5,'fence_height_meters'=>2.2,'fence_position'=>'left'], $stored);
        self::assertSame(['mode'=>'outdoor','showOverview'=>true,'fence'=>true,'fenceOffset'=>6.5,'fenceHeight'=>2.2,'fencePosition'=>'left'], CourtAdjacentArea::scene($stored, true));
    }

    public function test_room_discards_stale_fence_and_hidden_mode_cannot_expand_overview(): void
    {
        self::assertSame(['mode'=>'room','show_overview'=>true], CourtAdjacentArea::attributes(['mode'=>'room','show_overview'=>1,'fence_enabled'=>1,'fence_offset_meters'=>8], true));
        self::assertFalse(CourtAdjacentArea::scene(['mode'=>'none','show_overview'=>1], true)['showOverview']);
        self::assertFalse(CourtAdjacentArea::scene(['mode'=>'outdoor','fence_enabled'=>'0'], true)['fence']);
    }
}
