<?php
namespace App\Modules\Venue\Presentation\Http\Controllers;

use App\Modules\Venue\Application\Services\CourtGameSession;
use App\Modules\Venue\Application\Services\CourtGamePlayerData;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\Identity\Application\Services\UsernameSuggestionService;
use App\Modules\Identity\Application\UseCases\RegisterUserHandler;
use App\Modules\Identity\Application\UseCases\AuthHandler;
use App\Modules\Identity\Application\DTO\PrivacyConsentDTO;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CourtGameController
{
    public function __construct(private readonly CourtGameSession $games) {}

    private function court(Request $request, int $court): VenueCourt
    {
        $item = VenueCourt::query()->with('venue')->findOrFail($court);
        abort_unless($item->isPublished() && $item->venue && app(VenueAccessResolver::class)->canView($request->user(), $item->venue), 404);
        return $item;
    }

    private function response(?array $state, Request $request, array $extra = []): JsonResponse
    {
        return response()->json(['game' => $this->games->projection($state, $request->user()?->canonical()), ...$extra])
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function show(Request $request, int $court): JsonResponse
    {
        $item = $this->court($request, $court);
        if ($request->boolean('appearance')) {
            $viewer = $request->user()?->canonical();
            abort_unless($viewer && ! $viewer->isBlocked() && ! $viewer->trashed(), 403);

            return response()->json([
                'id' => (int) $viewer->id,
                'appearance' => app(CourtGamePlayerData::class)->courtAppearance($viewer),
            ])->header('Cache-Control', 'private, no-store');
        }

        return $this->response($this->games->read($item), $request);
    }

    public function command(Request $request, int $court): JsonResponse
    {
        $item = $this->court($request,$court);
        $user = $request->user()?->canonical();
        abort_unless($user && ! $user->isBlocked() && ! $user->trashed(), 403);
        $rules = [
            'action' => 'required|in:start,join,invite,update,leave,activity,request_join,decide_join,control',
            'tab' => 'required|string|size:36|uuid',
            'id' => 'required_unless:action,start|nullable|uuid',
            'mode' => 'required_if:action,start|in:individual,shared,activity,request',
            'capacity' => 'required_if:action,start|integer|in:2,3',
            'token' => 'nullable|string|size:48|regex:/^[a-f0-9]+$/',
            'requestId' => 'required_if:action,decide_join|uuid',
            'accept' => 'required_if:action,decide_join|boolean',
            'activity' => 'required_if:action,activity|array:sequence,mode,slots,match',
            'activity.sequence' => 'required_with:activity|integer|min:1|max:9007199254740991',
            'activity.mode' => 'required_with:activity|in:practice,partner,defense,full,team',
            'activity.match' => 'nullable|array:rim,score,opening,checking,started,size',
            'activity.match.rim' => 'required_with:activity.match|array|list|size:3',
            'activity.match.rim.*' => 'numeric|between:-100,100',
            'activity.match.score' => 'required_with:activity.match|array|list|size:2',
            'activity.match.score.*' => 'integer|between:0,100000',
            'activity.match.size' => 'sometimes|integer|in:2,3',
            'activity.match.opening' => 'required_with:activity.match|integer|between:0,6',
            'activity.match.checking' => 'required_with:activity.match|boolean',
            'activity.match.started' => 'required_with:activity.match|boolean',
            'control' => 'required_if:action,control|array:sequence,motion,heading,walk,gather,call,actions',
            'control.sequence' => 'required_with:control|integer|min:1|max:9007199254740991',
            'control.motion' => 'required_with:control|array|list|size:2',
            'control.motion.*' => 'numeric|between:-1,1',
            'control.heading' => 'required_with:control|array|list|size:2',
            'control.heading.*' => 'numeric|between:-1,1',
            'control.walk' => 'required_with:control|boolean',
            'control.gather' => 'required_with:control|numeric|between:-1,1.25',
            'control.call' => 'required_with:control|boolean',
            'control.actions' => 'sometimes|array|list|max:8',
            'control.actions.*' => 'required|array:type,dir,pitch,quality,strength',
            'control.actions.*.type' => 'required|in:shot,pass,behindPass,stepBack,jump,fakePass,block,steal,defend,feint',
            'control.actions.*.dir' => 'nullable|array|list|size:2',
            'control.actions.*.dir.*' => 'numeric|between:-1,1',
            'control.actions.*.pitch' => 'nullable|numeric|between:-1.6,1.6',
            'control.actions.*.quality' => 'nullable|numeric|between:-4,4',
            'control.actions.*.strength' => 'nullable|numeric|between:0,1',
            'activity.slots' => 'required_with:activity|array|list|min:1|max:7',
            'activity.slots.*' => 'required|array:actor,parked,striped,number,frame,rest',
            'activity.slots.*.actor' => 'required|boolean',
            'activity.slots.*.parked' => 'required|boolean',
            'activity.slots.*.striped' => 'required|boolean',
            'activity.slots.*.number' => 'required|string|regex:/^[0-9]{2}$/',
            'activity.slots.*.rest' => 'nullable|array|list|size:11',
            'activity.slots.*.rest.*' => 'numeric|between:-6.3,6.3',
            'activity.slots.*.frame' => 'required|array:ballId,position,velocity,flying,dribbling,held,spin,score,sequence,ring,time,resetSerial,dribbleClock,athlete,motion,defense,lift,quickRelease,gesture',
            'ball' => 'required_if:action,update|array:ballId,position,velocity,flying,dribbling,held,spin,score,sequence,ring,time,resetSerial,dribbleClock,athlete,motion,defense,lift,quickRelease,gesture',
            'ball.resetSerial' => 'nullable|integer|between:0,1000000000',
            'ball.lift' => 'sometimes|numeric|between:0,1.5',
            'ball.quickRelease' => 'sometimes|boolean',
            'ball.defense' => 'sometimes|array|list|size:2',
            'ball.defense.*' => 'numeric|between:0,1',
            'ball.gesture' => 'sometimes|array|list|min:3|max:4',
            'ball.gesture.*' => 'numeric|between:-1,1',
            'ball.motion' => 'sometimes|array|list|min:10|max:16',
            'ball.motion.*' => 'numeric|between:-100,100',
            'ball.athlete' => 'sometimes|array|list|size:7',
            'ball.athlete.*' => 'numeric|between:-100,100',
            'ball.dribbleClock' => 'nullable|numeric|between:0,10000000',
            'ball.time' => 'nullable|integer|min:1|max:9007199254740991',
            'ball.ballId' => 'required_with:ball|integer|between:1,3',
            'ball.position' => 'required_with:ball|array|list|size:3',
            'ball.position.*' => 'numeric|between:-100,100',
            'ball.velocity' => 'required_with:ball|array|list|size:3',
            'ball.velocity.*' => 'numeric|between:-100,100',
            'ball.flying' => 'required_with:ball|boolean',
            'ball.dribbling' => 'required_with:ball|boolean',
            'ball.held' => 'required_with:ball|boolean',
            'ball.spin' => 'required_with:ball|numeric|between:0,10000000',
            'ball.score' => 'required_with:ball|integer|between:0,100000',
            'ball.ring' => 'nullable|integer|between:0,1',
            'ball.sequence' => 'required_with:ball|integer|min:1|max:9007199254740991',
            'frames' => 'sometimes|array|list|min:1|max:24',
            'frames.*' => 'required|array:ballId,position,velocity,flying,dribbling,held,spin,score,sequence,ring,time,resetSerial,dribbleClock,athlete,motion,defense,lift,quickRelease,gesture',
        ];
        foreach ($rules as $field => $rule) {
            if (str_starts_with($field, 'ball.')) {
                $rules['frames.*.'.substr($field, 5)] = str_replace('required_with:ball', 'required', $rule);
                $rules['activity.slots.*.frame.'.substr($field, 5)] = str_replace('required_with:ball', 'required', $rule);
            }
        }
        $rules['frames.*.time'] = 'required|integer|min:1|max:9007199254740991';
        $rules['activity.slots.*.frame.time'] = $rules['frames.*.time'];
        $rules['activity.slots.*.frame.ballId'] = 'required|integer|between:1,7|distinct';
        $rules['activity.slots.*.frame.lift'] = 'sometimes|numeric|between:0,1.5';
        $data = $request->validate($rules);
        // The last frame is the canonical snapshot, never an independent claim.
        if (isset($data['frames'])) $data['ball'] = end($data['frames']);
        $id = $data['id'] ?? '';
        $tab = $data['tab'];
        if ($data['action'] === 'invite') {
            $token = $this->games->invitation($item,$user,$id);
            $url = route('venues.courts.show', [$item->venue->routeIdentifier(), $item->routeIdentifier(), 'game_invite' => $token, 'game_id' => $id]).'#game';
            return $this->response($this->games->read($item),$request,['url'=>$url]);
        }
        $state = match($data['action']) {
            'start' => $this->games->start($item,$user,$data['mode']==='shared'?2:(int)$data['capacity'],$data['mode'],$tab),
            'join' => $this->games->join($item,$user,$id,$data['token']??null,$tab),
            'update' => $this->games->update($item,$user,$id,$tab,$data['ball'],$data['frames']??[]),
            'leave' => $this->games->leave($item,$user,$id,$tab),
            'activity' => $this->games->activity($item,$user,$id,$tab,$data['activity']),
            'request_join' => $this->games->requestJoin($item,$user,$id,$tab),
            'decide_join' => $this->games->decideJoin($item,$user,$id,$tab,$data['requestId'],(bool)$data['accept']),
            'control' => $this->games->control($item,$user,$id,$tab,$data['control']),
        };
        if (in_array($data['action'], ['update','activity','control'], true)) return response()->json(['revision'=>$state['revision']])->header('Cache-Control','private, no-store');
        return $this->response($state,$request);
    }

    public function shots(Request $request, int $court): JsonResponse
    {
        $this->court($request, $court);
        $user = $request->user()?->canonical();
        abort_unless($user && ! $user->isBlocked() && ! $user->trashed(), 403);
        $data = $request->validate([
            'attempts' => 'required|array|list|min:1|max:20',
            'attempts.*' => 'required|array:id,kind,cap,made',
            'attempts.*.id' => 'required|uuid',
            'attempts.*.kind' => 'required|in:three,mid,freeThrow',
            'attempts.*.cap' => 'required|integer|between:700,950',
            'attempts.*.made' => 'required|boolean',
        ]);
        foreach ($data['attempts'] as $attempt) {
            $cap = (int) $attempt['cap'];
            abort_unless($attempt['kind'] === 'three' ? in_array($cap, [700, 800, 900, 950], true) : $cap >= 900, 422);
        }
        // Client-reported practice results are not authoritative sports statistics.
        $skills = app(\App\Modules\Venue\Application\Services\CourtGameShotProgress::class)->record($user, $data['attempts']);
        return response()->json(['skills' => $skills])->header('Cache-Control', 'private, no-store');
    }

    public function register(Request $request, int $court): JsonResponse
    {
        $item = $this->court($request,$court);
        abort_if($request->user(),409);
        $request->merge(['nickname'=>strtolower(trim((string)$request->input('nickname')))]);
        $data = $request->validate([
            'nickname' => ['required','string','regex:/^[a-z][a-z0-9_]{1,28}[a-z0-9]$/'],
            'privacy_consent' => ['accepted'],
            'game_id' => ['required','uuid'],
            'token' => ['nullable','string','size:48','regex:/^[a-f0-9]+$/'],
        ]);
        $game = $this->games->read($item);
        abort_unless($game && !$game['ended'] && $game['id']===$data['game_id'],410,'Игра завершена.');
        abort_if(count($game['players']) >= $game['capacity'],409,'Все места заняты.');
        if ($game['mode']==='individual') abort_unless(isset($game['links'][hash('sha256',$data['token']??'')]) && $game['links'][hash('sha256',$data['token']??'')]['used']===null,403);
        elseif (!empty($data['token'])) abort_unless(isset($game['links'][hash('sha256',$data['token'])]),403);
        if (!app(UsernameSuggestionService::class)->isAvailable($data['nickname'])) {
            throw ValidationException::withMessages(['nickname'=>'Этот никнейм уже занят.']);
        }
        $password=bin2hex(random_bytes(12)).'Aa1!';
        $user=DB::transaction(function () use ($data,$password,$request) {
            $user=app(RegisterUserHandler::class)->handle(
                username:$data['nickname'],password:$password,
                privacyConsent:new PrivacyConsentDTO(documentVersion:(string)config('legal.personal_data_consent_version'),
                    acceptedAt:CarbonImmutable::now(),source:'court_game',ipAddress:$request->ip(),userAgent:$request->userAgent()),
                registrationChannel:UserRegistrationChannelEnum::OTHER,
            );
            $user->forceFill(['nickname'=>$data['nickname'],'is_temporary_password'=>true])->save();
            return $user;
        });
        $login=app(AuthHandler::class)->login($user->username,$password,false);
        abort_if($login->status==='error',401);
        return response()->json(['username'=>$user->username,'password'=>$password,'csrf_token'=>csrf_token()])
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }
}
