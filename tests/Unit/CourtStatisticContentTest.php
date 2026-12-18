<?php

namespace Tests\Unit;

use App\Modules\Venue\Application\Services\CourtStatisticContent;
use PHPUnit\Framework\TestCase;

final class CourtStatisticContentTest extends TestCase
{
    public function test_describes_actual_conditions_without_inventing_details(): void
    {
        $text = CourtStatisticContent::describe(['type'=>'Тренировка','title'=>'Открытая тренировка','time'=>'20.12.2026 · 18:00–20:00','court'=>'Зал 2','confirmed'=>true,'paid'=>true,'cost'=>125050,'limit'=>12,'description'=>'Для взрослых.']);
        self::assertStringContainsString('1 250,50 ₽',$text);
        self::assertStringContainsString('Зал 2',$text);
        self::assertStringContainsString('Лимит участников: 12',$text);
        self::assertStringNotContainsString('предварительные',$text);
    }

    public function test_unknown_price_time_and_hall_are_not_guessed(): void
    {
        $text = CourtStatisticContent::describe(['type'=>null,'title'=>'Игра','time'=>'20.12.2026 · 18:00–20:00','court'=>null,'confirmed'=>false,'paid'=>true,'cost'=>null,'limit'=>null,'description'=>'']);
        self::assertStringContainsString('Дата и время предварительные',$text);
        self::assertStringContainsString('стоимость уточняется',$text);
        self::assertStringNotContainsString('Зал',$text);
        self::assertStringNotContainsString('Лимит',$text);
    }
}
