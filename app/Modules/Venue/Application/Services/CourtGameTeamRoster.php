<?php
namespace App\Modules\Venue\Application\Services;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Event\Domain\Enums\GameStatisticsStatusEnum;
use App\Modules\Event\Domain\Models\GamePlayerStatistic;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Privacy;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Support\PlayerCharacterAppearanceOptions as Appearance;
use App\Modules\Team\Domain\Enums\TeamInvitationStatusEnum;
use App\Modules\Team\Domain\Enums\TeamMemberTypeEnum;
use App\Modules\Team\Domain\Enums\TeamStatusEnum;
use App\Modules\Team\Domain\Models\Team;

final class CourtGameTeamRoster
{
    public function __construct(private readonly CourtGamePlayerData $players, private readonly UserPrivacyAccessService $privacy) {}
    private function memberships()
    {
        return ContractMembership::query()->where('scope_type', ContractMembershipScopeTypeEnum::TEAM->value)
            ->where('invitation_status', TeamInvitationStatusEnum::ACCEPTED->value)
            ->withSportRole(TeamMemberTypeEnum::PLAYER)
            ->whereHas('contract', fn ($q) => $q->where('status', ContractStatusEnum::ACTIVE->value)
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now())));
    }
    private function mine(User $viewer)
    {
        abort_if($viewer->isBlocked() || $viewer->trashed() || $viewer->isAnonymized(), 403);
        return $this->memberships()->whereIn('user_id', $viewer->identityIds());
    }
    private function team(Team $team, ContractMembership $membership): array
    {
        return ['id'=>(int)$team->id,'name'=>$team->name,'number'=>$membership->formattedJerseyNumber(),
            'kit'=>$team->uniformDesign ? route('uniforms.teams.show',$team->id,false) : null];
    }
    public function teams(User $viewer): array
    {
        $viewer=$viewer->canonical();
        $mine=$this->mine($viewer)->orderByDesc('id')->get()->unique('scope_id')->keyBy('scope_id');
        return Team::query()->where('status',TeamStatusEnum::ACTIVE->value)->whereIn('id',$mine->keys())
            ->with('uniformDesign')->orderBy('name')->get()->map(fn(Team $team)=>$this->team($team,$mine->get($team->id)))->values()->all();
    }
    public function roster(User $viewer,int $teamId): array
    {
        $viewer=$viewer->canonical();
        $mine=$this->mine($viewer)->where('scope_id',$teamId)->orderByDesc('id')->firstOrFail();
        $team=Team::query()->where('status',TeamStatusEnum::ACTIVE->value)->with('uniformDesign')->findOrFail($teamId);
        $members=[];$seen=[(int)$viewer->id=>true];
        foreach($this->memberships()->where('scope_id',$teamId)
            ->with(['user.profile.activeAvatar','user.playerObjectiveAssessment','user.playerProfile.selfAssessment'])
            ->orderByDesc('is_default_starter')->orderByDesc('is_captain')->orderByDesc('id')->get() as $membership){
            $user=$membership->user?->canonical();
            if(!$user||isset($seen[$user->id])||$user->trashed()||$user->isBlocked()||$user->isAnonymized())continue;
            $seen[$user->id]=true;
            if(!$user->hasActiveRole('player')||!$this->privacy->allows($user,$viewer,Privacy::PROFILE)
                ||!$this->privacy->allows($user,$viewer,Privacy::ROLE_PLAYER)||!$this->privacy->allows($user,$viewer,Privacy::PLAYER_TEAMS))continue;
            $user->loadMissing(['profile.activeAvatar','playerObjectiveAssessment','playerProfile.selfAssessment']);
            $stats=$this->privacy->allows($user,$viewer,Privacy::PLAYER_CHARACTERISTICS);
            $gender=$this->privacy->allows($user,$viewer,Privacy::PROFILE_GENDER)?Appearance::normalizeGender($user->profile?->gender?->value):null;
            $profile=$stats?$user->playerProfile:null;
            $appearance=Appearance::defaults($gender??'male');
            $appearance['gender']=$gender;
            $appearance['portrait']=$this->privacy->allows($user,$viewer,Privacy::AVATAR)?$user->profile?->avatarUrl():null;
            $chest=$stats&&$gender==='female'?data_get($profile?->extra,'character.chest_volume'):null;
            $appearance['chest_volume']=$gender==='female'?(in_array($chest,Appearance::CHEST_VOLUMES,true)?$chest:'medium'):null;
            $appearance['attributes']=[];
            $skills=[];
            if($stats){
                $a=$user->playerObjectiveAssessment;$s=$profile?->selfAssessment;
                $free=GamePlayerStatistic::query()->whereIn('user_id',$user->identityIds())
                    ->whereHas('game',fn($q)=>$q->where('statistics_status',GameStatisticsStatusEnum::CONFIRMED->value))
                    ->selectRaw('COALESCE(SUM(free_throw_made),0) as made, COALESCE(SUM(free_throw_attempted),0) as attempted')->first();
                $skills=['three'=>$a?->long_range_shooting??$s?->long_range_shooting,'mid'=>$a?->mid_range_shooting??$s?->mid_range_shooting,
                    'freeThrow'=>(int)$free->attempted>0?round(10*$free->made/$free->attempted,2):null,
                    'speed'=>$s?->speed,'defense'=>$s?->defense??$a?->defense,'handling'=>$s?->ball_handling,'stamina'=>$s?->stamina??$a?->stamina];
                foreach($skills as $key=>$v)$skills[$key]=is_numeric($v)?round(max(0,min(10,(float)$v)),3):null;
            }
            $members[]=['id'=>(int)$user->id,'name'=>$user->nickname?:$user->username,'number'=>$membership->formattedJerseyNumber(),
                'starter'=>(bool)$membership->is_default_starter,'captain'=>(bool)$membership->is_captain,
                'height'=>$profile?->height_cm,'weight'=>$profile?->weight_kg,'body'=>$profile?->body_type?->value,
                'build'=>$stats?$this->players->buildFor($user,$viewer):null,'appearance'=>$appearance,'skills'=>$skills];
        }
        return ['team'=>$this->team($team,$mine),'members'=>$members];
    }
}
