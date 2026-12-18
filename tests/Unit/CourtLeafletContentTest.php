<?php
namespace Tests\Unit;
use App\Modules\Venue\Application\Services\CourtLeafletContent;
use PHPUnit\Framework\TestCase;
final class CourtLeafletContentTest extends TestCase
{
    public function test_event_selection_and_unavailable_event(): void
    {
        $items = [['id'=>1,'title'=>'Игра','time'=>'20.12.2026 · 18:00–20:00','court'=>null],['id'=>2,'title'=>'Тренировка','time'=>'21.12.2026 · 19:00–21:00','court'=>'Зал 2']];
        self::assertCount(2,CourtLeafletContent::items(['flyer_mode'=>'events'],$items));
        self::assertSame('2',CourtLeafletContent::items(['flyer_mode'=>'events','flyer_event_id'=>2],$items)[0]['id']);
        self::assertSame([],CourtLeafletContent::items(['flyer_mode'=>'events','flyer_event_id'=>3],$items));
        self::assertSame([],CourtLeafletContent::items(['flyer_mode'=>'events'],[]));
    }
    public function test_custom_and_disabled(): void
    {
        self::assertSame([],CourtLeafletContent::items(['flyer_mode'=>'none'],[]));
        self::assertSame([],CourtLeafletContent::items(['flyer_mode'=>'text','flyer_title'=>'  '],[]));
        self::assertSame([['id'=>'custom','kind'=>'text','title'=>'Правила','time'=>'','court'=>null,'text'=>'Текст']],CourtLeafletContent::items(['flyer_mode'=>'text','flyer_title'=>' Правила ','flyer_text'=>' Текст '],[]));
    }
}
