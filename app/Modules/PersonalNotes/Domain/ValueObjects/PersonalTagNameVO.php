<?php

namespace App\Modules\PersonalNotes\Domain\ValueObjects;

use Illuminate\Validation\ValidationException;
use Normalizer;

final readonly class PersonalTagNameVO
{
    public const MAX_LENGTH = 100;

    private function __construct(public string $name, public string $normalized) {}

    public static function from(string $input): self
    {
        $name = self::clean($input);
        $normalized = self::clean(mb_convert_case($name, MB_CASE_FOLD, 'UTF-8'));

        if ($name === '' || mb_strlen($name) > self::MAX_LENGTH || mb_strlen($normalized) > self::MAX_LENGTH
            || preg_match('/\p{C}/u', $name) !== 0) {
            throw ValidationException::withMessages(['tags' => 'Укажи непустой тег длиной до 100 символов.']);
        }

        return new self($name, $normalized);
    }

    public static function normalizedPrefix(string $input): string
    {
        return self::clean(mb_convert_case(self::clean($input), MB_CASE_FOLD, 'UTF-8'));
    }

    private static function clean(string $input): string
    {
        $normalized = Normalizer::normalize($input, Normalizer::FORM_C);
        if ($normalized === false) {
            throw ValidationException::withMessages(['tags' => 'Проверь символы в названии тега.']);
        }

        return trim(preg_replace('/\s+/u', ' ', $normalized) ?? '');
    }
}
