<?php

namespace App\Modules\Identity\Presentation\Http\Requests;

use App\Modules\Identity\Domain\Enums\Participation\PlayerBodyTypeEnum;
use App\Modules\Identity\Domain\Enums\Participation\PlayerPositionEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleEnum;
use App\Modules\Identity\Domain\Models\Participation\PlayerSelfAssessment;
use App\Modules\Identity\Domain\Support\PlayerCharacterAppearanceOptions;
use App\Modules\Identity\Domain\Support\PlayerCharacterFaceReferenceOptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

final class UpdatePlayerProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasActiveRole(UserParticipationRoleEnum::PLAYER->value) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $profileGender = PlayerCharacterAppearanceOptions::normalizeGender(
            $this->user()?->profile?->gender?->value,
        );
        $allowedHairstyles = PlayerCharacterAppearanceOptions::hairstylesForGender($profileGender);
        $allowedFacialHair = $profileGender === 'female'
            ? ['none']
            : PlayerCharacterAppearanceOptions::FACIAL_HAIR;

        $rules = [
            'section' => ['nullable', Rule::in(['physical', 'game'])],
            'mutation' => ['nullable', Rule::in([
                'render_mode',
                'face_reference',
                'face_reference_delete',
                'generate_2d',
                'generation_quote',
                'generation_preferences',
                'generation_history',
                'generation_primary',
            ])],
            'render_mode' => [
                'nullable',
                Rule::requiredIf(fn (): bool => $this->input('mutation') === 'render_mode'),
                Rule::in(PlayerCharacterAppearanceOptions::RENDER_MODES),
            ],
            'face_reference_slot' => [
                'nullable',
                Rule::requiredIf(fn (): bool => in_array($this->input('mutation'), ['face_reference', 'face_reference_delete'], true)),
                Rule::in(PlayerCharacterFaceReferenceOptions::SLOTS),
            ],
            'face_reference' => [
                'nullable',
                Rule::requiredIf(fn (): bool => $this->input('mutation') === 'face_reference'),
                'file',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],
            'generation_uniform_source' => ['nullable', Rule::in(['neutral', 'team', 'mine'])],
            'generation_uniform_design_id' => ['nullable', 'integer', 'min:1'],
            'generation_team_id' => ['nullable', 'integer', 'min:1'],
            'generation_id' => [
                'nullable',
                Rule::requiredIf(fn (): bool => $this->input('mutation') === 'generation_primary'),
                'uuid',
            ],
            'generation_face_references' => ['nullable', 'array:front,left,right'],
            'generation_face_references.*' => [
                'file',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],
            'height_cm' => ['nullable', 'integer', 'between:150,220'],
            'weight_kg' => ['nullable', 'integer', 'between:40,140'],
            'jump_cm' => ['sometimes', 'integer', 'between:30,200'],
            'body_type' => ['nullable', Rule::enum(PlayerBodyTypeEnum::class)],
            'positions' => ['nullable', 'array', 'max:5'],
            'positions.*' => ['required', 'distinct', Rule::enum(PlayerPositionEnum::class)],
            'experience_started_year' => [
                'nullable',
                'integer',
                'between:'.(now()->year - 50).','.(now()->year - 10),
            ],
            'comment' => ['nullable', 'string', 'max:1000'],
            'self_assessment' => ['nullable', 'array:'.implode(',', array_keys(PlayerSelfAssessment::SKILLS))],
            'character' => ['nullable', 'array:skin_tone,hairstyle,hair_color,facial_hair,uniform_kit,shoes,attributes,chest_volume,adiposity,'.implode(',', array_keys(PlayerCharacterAppearanceOptions::COURT_WARDROBE))],
            ...PlayerCharacterAppearanceOptions::courtWardrobeRules('character.'),
            'character.skin_tone' => ['sometimes', Rule::in(PlayerCharacterAppearanceOptions::SKIN_TONES)],
            'character.hairstyle' => ['sometimes', Rule::in($allowedHairstyles)],
            'character.hair_color' => ['sometimes', Rule::in(PlayerCharacterAppearanceOptions::HAIR_COLORS)],
            'character.facial_hair' => ['sometimes', Rule::in($allowedFacialHair)],
            'character.uniform_kit' => ['sometimes', Rule::in(PlayerCharacterAppearanceOptions::UNIFORM_KITS)],
            'character.shoes' => ['nullable', Rule::in(PlayerCharacterAppearanceOptions::SHOES)],
            'character.attributes' => ['nullable', 'array', 'max:7'],
            'character.attributes.*' => ['required', 'distinct', Rule::in(PlayerCharacterAppearanceOptions::ATTRIBUTES)],
            'character.chest_volume' => ['nullable', Rule::in(PlayerCharacterAppearanceOptions::CHEST_VOLUMES)],
            'character.adiposity' => ['nullable', Rule::in(PlayerCharacterAppearanceOptions::ADIPOSITY_LEVELS)],
            'redirect_to' => ['nullable', Rule::in(['role', 'account'])],
        ];

        foreach (array_keys(PlayerSelfAssessment::SKILLS) as $skill) {
            $rules['self_assessment.'.$skill] = ['nullable', 'integer', 'between:1,10'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'face_reference.max' => 'Фото лица должно быть не больше 5 МБ.',
            'face_reference.mimes' => 'Фото лица должно быть в формате JPG, PNG или WebP.',
            'generation_face_references.*.max' => 'Каждое фото лица должно быть не больше 5 МБ.',
            'generation_face_references.*.mimes' => 'Фото лица должно быть в формате JPG, PNG или WebP.',
        ];
    }

    public function mutation(): ?string
    {
        $mutation = $this->validated('mutation');

        return is_string($mutation) && $mutation !== '' ? $mutation : null;
    }

    public function renderMode(): ?string
    {
        $renderMode = $this->validated('render_mode');

        return is_string($renderMode) && $renderMode !== '' ? $renderMode : null;
    }

    public function faceReferenceSlot(): ?string
    {
        $slot = $this->validated('face_reference_slot');

        return is_string($slot) && $slot !== '' ? $slot : null;
    }

    public function faceReferenceFile(): ?UploadedFile
    {
        $file = $this->file('face_reference');

        return $file instanceof UploadedFile ? $file : null;
    }

    public function generationId(): ?string
    {
        $generationId = $this->validated('generation_id');

        return is_string($generationId) && $generationId !== '' ? $generationId : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function section(): ?string
    {
        return $this->validated('section');
    }

    /** A tab can update its own fields without clearing those on the other tab. */
    public function profileDataForSection(): array
    {
        $data = $this->profileData();
        if ($this->section() === 'physical' && $this->has('jump_cm')) {
            $data['jump_cm'] = $this->integer('jump_cm');
        }

        // A disabled protected field is absent from the request. Never erase it
        // when the remaining fields of the physical/game section are saved.
        foreach (['height_cm', 'experience_started_year'] as $protected) {
            if (! $this->exists($protected)) {
                unset($data[$protected]);
            }
        }

        return match ($this->section()) {
            'physical' => array_intersect_key($data, array_flip(['height_cm', 'weight_kg', 'jump_cm', 'body_type'])),
            'game' => array_intersect_key($data, array_flip(['experience_started_year', 'comment'])),
            default => $data,
        };
    }

    public function profileData(): array
    {
        return [
            'height_cm' => $this->nullableInteger('height_cm'),
            'weight_kg' => $this->nullableInteger('weight_kg'),
            'body_type' => $this->filled('body_type')
                ? PlayerBodyTypeEnum::from($this->string('body_type')->toString())
                : ($this->section() === 'physical' ? PlayerBodyTypeEnum::NORMAL : null),
            'experience_started_year' => $this->nullableInteger('experience_started_year'),
            'comment' => $this->filled('comment') ? trim($this->string('comment')->toString()) : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function characterAppearance(): ?array
    {
        if (! $this->has('character')) {
            return null;
        }

        $profileGender = PlayerCharacterAppearanceOptions::normalizeGender(
            $this->user()?->profile?->gender?->value,
        );
        // This form now edits only physique, clothing and equipment. Keep
        // historical skin/hair settings that are no longer visible.
        $stored = data_get($this->user()?->playerProfile?->extra, 'character', []);
        $submitted = (array) $this->validated('character');
        $character = array_merge(
            PlayerCharacterAppearanceOptions::defaults($profileGender),
            is_array($stored) ? $stored : [],
            $submitted,
        );

        return [
            'version' => PlayerCharacterAppearanceOptions::VERSION,
            'gender' => $profileGender,
            'skin_tone' => (string) $character['skin_tone'],
            'hairstyle' => (string) $character['hairstyle'],
            'hair_color' => (string) $character['hair_color'],
            'facial_hair' => $profileGender === 'female'
                ? 'none'
                : (string) $character['facial_hair'],
            ...PlayerCharacterAppearanceOptions::courtWardrobe($character),
            'uniform_kit' => (string) $character['uniform_kit'],
            'shoes' => (string) ($character['shoes'] ?? 'white'),
            // No checked accessories means clear the previous selection.
            'attributes' => PlayerCharacterAppearanceOptions::normalizeAttributes(
                (array) ($submitted['attributes'] ?? []),
            ),
            'chest_volume' => $profileGender === 'female'
                ? ($character['chest_volume'] ?? null)
                : null,
            'adiposity' => $character['adiposity'] ?? 'average',
        ];
    }

    /**
     * @return array<string, UploadedFile>
     */
    public function generationFaceReferenceFiles(): array
    {
        $files = $this->file('generation_face_references', []);

        if (! is_array($files)) {
            return [];
        }

        $result = [];
        foreach (PlayerCharacterFaceReferenceOptions::SLOTS as $slot) {
            $file = $files[$slot] ?? null;

            if ($file instanceof UploadedFile) {
                $result[$slot] = $file;
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function generationOptions(): array
    {
        $options = [];

        if ($this->has('height_cm')) {
            $options['height_cm'] = $this->nullableInteger('height_cm');
        }

        if ($this->has('weight_kg')) {
            $options['weight_kg'] = $this->nullableInteger('weight_kg');
        }

        if ($this->has('body_type')) {
            $options['body_type'] = $this->filled('body_type')
                ? $this->string('body_type')->toString()
                : null;
        }

        if ($this->has('generation_uniform_source')) {
            $options['uniform_source'] = (string) $this->input('generation_uniform_source');
        }
        if ($this->filled('generation_uniform_design_id')) {
            $options['uniform_design_id'] = (int) $this->input('generation_uniform_design_id');
        }
        if ($this->has('generation_team_id')) {
            $options['team_id'] = $this->filled('generation_team_id')
                ? (int) $this->input('generation_team_id')
                : null;
        }

        if ($this->has('character')) {
            $options['character'] = $this->characterAppearance();
        }

        return $options;
    }

    /**
     * @return array<int, PlayerPositionEnum>
     */
    public function positions(): array
    {
        return collect($this->validated('positions', []))
            ->map(fn (string $position): PlayerPositionEnum => PlayerPositionEnum::from($position))
            ->all();
    }

    /**
     * @return array<string, int|null>
     */
    public function selfAssessment(): array
    {
        return collect(PlayerSelfAssessment::SKILLS)
            ->mapWithKeys(fn (string $label, string $skill): array => [
                $skill => $this->nullableInteger('self_assessment.'.$skill),
            ])
            ->all();
    }

    public function shouldClose(): bool
    {
        return $this->validated('redirect_to') === 'account';
    }

    private function nullableInteger(string $key): ?int
    {
        return $this->filled($key) ? (int) $this->input($key) : null;
    }
}
