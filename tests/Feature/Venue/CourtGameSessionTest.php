<?php

namespace Tests\Feature\Venue;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\CourtGameSession;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Infrastructure\Broadcasting\CourtGameChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CourtGameSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['court-game.network_enabled' => true, 'court-game.local_experiment' => false]);
    }


    public function test_invitation_capacity_and_ball_ownership_are_enforced_by_server(): void
    {
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        Event::fake([CourtGameChanged::class]);
        $venue = Venue::factory()->create(['type' => VenueTypeEnum::SPORTS_HALL,
            'status' => VenueStatusEnum::CONFIRMED, 'is_published' => true]);
        $court = $venue->primaryCourt()->firstOrFail();
        $users = User::factory()->count(4)->create();
        $tabs = array_map(fn () => (string) Str::uuid(), range(0, 3));
        $url = route('court-games.command', $court->id);
        $command = function (int $index, array $data) use ($users, $tabs, $url) {
            return $this->actingAs($users[$index])->postJson($url, ['tab' => $tabs[$index], ...$data]);
        };

        $this->postJson($url, ['action' => 'start', 'tab' => $tabs[0], 'capacity' => 3, 'mode' => 'individual'])->assertForbidden();
        $id = $command(0, ['action' => 'start', 'capacity' => 3, 'mode' => 'individual'])->assertOk()->json('game.id');
        $command(1, ['action' => 'join', 'id' => $id])->assertForbidden();
        $invite = function () use ($command, $id): string {
            $link = $command(0, ['action' => 'invite', 'id' => $id])->assertOk()->json('url');
            parse_str(parse_url($link, PHP_URL_QUERY), $params);
            return $params['game_invite'];
        };
        $first = $invite();
        $second = $invite();
        $command(0, ['action' => 'invite', 'id' => $id])->assertConflict();
        $command(1, ['action' => 'join', 'id' => $id, 'token' => $first])->assertOk();
        $command(2, ['action' => 'join', 'id' => $id, 'token' => $first])->assertForbidden();
        $command(2, ['action' => 'join', 'id' => $id, 'token' => $second])->assertOk();
        $command(3, ['action' => 'join', 'id' => $id])->assertConflict();

        $frame = ['ballId' => 2, 'position' => [0, 0.12, 0], 'velocity' => [0, 0, 0],
            'flying' => false, 'dribbling' => false, 'held' => false, 'spin' => 0,
            'score' => 3, 'sequence' => 1, 'ring' => 0, 'time' => 1000, 'resetSerial' => 1, 'dribbleClock' => 0,
            'athlete' => [-3, 1, 0, 0, 0, -1, -1],
            'defense' => [0.35, 0],
            'motion' => [1, 0, 0, -1, 2, 0.5, 0, 0, 1, 3]];
        $update = ['action' => 'update', 'id' => $id, 'ball' => $frame, 'frames' => [$frame]];
        $command(0, $update)->assertForbidden();
        $invalid = $update;
        $invalid['frames'][0]['athlete'][0] = 1000;
        $command(1, $invalid)->assertUnprocessable();
        $invalid = $update;
        array_pop($invalid['frames'][0]['motion']);
        $command(1, $invalid)->assertUnprocessable();
        $invalid = $update;
        $invalid['frames'][0]['defense'][0] = 15;
        $command(1, $invalid)->assertUnprocessable();
        $command(1, $update)->assertOk();
        $command(1, $update)->assertConflict();
        $service = app(CourtGameSession::class);
        $spectator = $service->projection($service->read($court), null);
        $this->assertSame([1, 2, 3], array_column($spectator['players'], 'ballId'));
        $this->assertSame($frame['athlete'], $spectator['players'][1]['state']['athlete']);
        $this->assertSame($frame['defense'], $spectator['players'][1]['state']['defense']);
        $this->assertSame($frame['motion'], $spectator['players'][1]['state']['motion']);
        $this->assertSame(3, $spectator['players'][1]['state']['score']);
        $this->assertArrayNotHasKey('links', $spectator);
        $this->assertArrayNotHasKey('userId', $spectator['players'][1]);
        $command(0, ['action' => 'leave', 'id' => $id])->assertOk()->assertJsonPath('game', null);

        $shared = $command(0, ['action' => 'start', 'capacity' => 3, 'mode' => 'shared'])
            ->assertOk()->assertJsonPath('game.capacity', 2)->json('game.id');
        $command(1, ['action' => 'join', 'id' => $shared])->assertOk();
        $command(2, ['action' => 'join', 'id' => $shared])->assertConflict();
        $command(0, ['action' => 'leave', 'id' => $shared])->assertOk();
    }

    public function test_activity_stream_and_owner_approved_admission(): void
    {
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        Event::fake([CourtGameChanged::class]);
        $venue = Venue::factory()->create(['type' => VenueTypeEnum::SPORTS_HALL,
            'status' => VenueStatusEnum::CONFIRMED, 'is_published' => true]);
        $court = $venue->primaryCourt()->firstOrFail();
        $users = User::factory()->count(3)->create();
        $tabs = array_map(fn () => (string) Str::uuid(), range(0, 2));
        $url = route('court-games.command', $court->id);
        $command = function (int $index, array $data) use ($users, $tabs, $url) {
            return $this->actingAs($users[$index])->postJson($url, ['tab'=>$tabs[$index], ...$data]);
        };
        $id = $command(0, ['action'=>'start','capacity'=>3,'mode'=>'activity'])->assertOk()->json('game.id');
        $command(1, ['action'=>'start','capacity'=>3,'mode'=>'activity'])->assertConflict();
        $command(1, ['action'=>'join','id'=>$id])->assertForbidden();
        $frame = ['ballId'=>7,'position'=>[0,0.12,0],'velocity'=>[0,0,0],
            'flying'=>false,'dribbling'=>false,'held'=>false,'spin'=>0,'score'=>0,
            'sequence'=>1,'ring'=>null,'time'=>1000,'resetSerial'=>1,'dribbleClock'=>0,
            'athlete'=>[-3,1,0,0,0,-1,-1],'defense'=>[0,0],'motion'=>[0,0,0,0,0,0,0,0,0,0]];
        $activity = ['sequence'=>1,'mode'=>'team','slots'=>[
            ['actor'=>false,'parked'=>false,'striped'=>true,'number'=>'07','frame'=>$frame],
        ]];
        $update = ['action'=>'activity','id'=>$id,'activity'=>$activity];
        $command(1, $update)->assertForbidden();
        $bad = $update;
        $bad['activity']['slots'][] = $activity['slots'][0];
        $command(0, $bad)->assertUnprocessable();
        $command(0, $update)->assertOk();
        $command(0, $update)->assertConflict();
        Event::assertDispatched(CourtGameChanged::class, fn ($event) => $event->activity !== null);
        $command(1, ['action'=>'request_join','id'=>$id])->assertOk()->assertJsonPath('game.requested', true)->assertJsonCount(0, 'game.requests');
        $owner = $this->actingAs($users[0])->getJson(route('court-games.show',$court->id))->assertOk();
        $owner->assertJsonPath('game.activity.slots.0.frame.ballId',7)->assertJsonCount(1,'game.requests');
        $requestId = $owner->json('game.requests.0.id');
        $command(2, ['action'=>'decide_join','id'=>$id,'requestId'=>$requestId,'accept'=>true])->assertForbidden();
        $command(0, ['action'=>'decide_join','id'=>$id,'requestId'=>$requestId,'accept'=>true])->assertOk()
            ->assertJsonPath('game.mode','request')->assertJsonCount(2,'game.players')->assertJsonPath('game.activity',null);
        $command(1, ['action'=>'join','id'=>$id])->assertOk();
        $command(2, ['action'=>'join','id'=>$id])->assertForbidden();
        $command(0, $update)->assertForbidden();
        $command(0, ['action'=>'leave','id'=>$id])->assertOk();

        // A real team scene can admit a guest into an existing bot slot.
        $id = $command(0, ['action'=>'start','capacity'=>3,'mode'=>'activity'])->assertOk()->json('game.id');
        $activity['match'] = ['rim'=>[9,3.05,0],'score'=>[4,2],'opening'=>0,'checking'=>false,'started'=>true];
        $activity['slots'][0] = ['actor'=>true,'parked'=>true,'striped'=>false,'number'=>'03','rest'=>null,'frame'=>[...$frame,'ballId'=>3]];
        $activity['slots'][] = ['actor'=>true,'parked'=>true,'striped'=>false,'number'=>'02','rest'=>null,'frame'=>[...$frame,'ballId'=>2,'gesture'=>[0.2,-1,0]]];
        $command(0, ['action'=>'activity','id'=>$id,'activity'=>$activity])->assertOk();
        $command(1, ['action'=>'request_join','id'=>$id])->assertOk();
        $owner = $this->actingAs($users[0])->getJson(route('court-games.show',$court->id))->assertOk();
        $requestId = $owner->json('game.requests.0.id');
        $command(0, ['action'=>'decide_join','id'=>$id,'requestId'=>$requestId,'accept'=>true])->assertOk()
            ->assertJsonPath('game.mode','hosted')->assertJsonPath('game.players.1.ballId',2)
            ->assertJsonPath('game.activity.match.score',[4,2]);
        $command(1, ['action'=>'join','id'=>$id])->assertOk();
        $control = ['action'=>'control','id'=>$id,'control'=>[
            'sequence'=>1,'motion'=>[1,0],'heading'=>[1,0],'walk'=>false,'gather'=>-1,'call'=>false,
            'actions'=>[['type'=>'behindPass','dir'=>[1,0],'pitch'=>0.1,'quality'=>null,'strength'=>0.5]],
        ]];
        $command(2, $control)->assertForbidden();
        $command(0, $control)->assertForbidden();
        $command(1, $control)->assertOk();
        $command(1, $control)->assertConflict();
        $bad = $control;$bad['control']['sequence']=2;$bad['control']['motion']=[9,0];
        $command(1,$bad)->assertUnprocessable();
        $command(1,['action'=>'update','id'=>$id,'ball'=>[...$frame,'ballId'=>2]])->assertConflict();
        Event::assertDispatched(CourtGameChanged::class, fn ($event) => ($event->control['ballId'] ?? null) === 2);
        // The fallback projection intentionally drops commands older than
        // 700 ms. Assert the stored command and construct a fresh projection
        // without relying on wall-clock timing of several HTTP requests.
        $service = app(CourtGameSession::class);
        $stored = $service->read($court);
        $this->assertSame(2,$stored['players'][1]['input']['ballId']);
        $this->assertSame('behindPass',$stored['players'][1]['input']['actions'][0]['type']);
        $stored['players'][1]['input']['received'] = (int) floor(microtime(true)*1000)+1000;
        $this->assertSame(2,$service->projection($stored,$users[0])['controls'][0]['ballId']);
        $this->assertSame([],$service->projection($stored,$users[2])['controls']);
        $this->actingAs($users[2])->getJson(route('court-games.show',$court->id))->assertOk()->assertJsonCount(0,'game.controls');
        $command(1,['action'=>'leave','id'=>$id])->assertOk()->assertJsonCount(1,'game.players')->assertJsonPath('game.activity.match.score',[4,2]);
        $command(1,$control)->assertForbidden();
        $command(0,['action'=>'leave','id'=>$id])->assertOk()->assertJsonPath('game',null);
    }
}
