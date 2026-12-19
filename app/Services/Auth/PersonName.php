<?php

namespace App\Services\Auth;

/**
 * What a person's name may be, and how an email greets them.
 *
 * A name is free text the product then prints: in emails, in the admin
 * portal, in Telegram notices. Until 2026-12-19 it was any 255 characters,
 * and the verification email opened "Hi {name}," — so a stranger could sign
 * up with someone else's address and a name like "your account is locked,
 * visit …", and that sentence arrived from support@pixel-alpha.com.
 *
 * Two walls. The rule keeps a name looking like a name (letters of any
 * alphabet, digits, spaces and . ' - _), which rules out links and markup.
 * The greeting is the one that matters for mail sent to an address nobody has
 * proven yet: one word, letters only.
 */
final class PersonName
{
    public const MAX = 100;

    /** Letters and marks of any script, digits, spaces, and . ' ’ - _ */
    private const PATTERN = "/^[\\p{L}\\p{M}\\p{N} .'’_-]+$/u";

    /** Validation rules for a `name` field. */
    public static function rules(bool $required = true): array
    {
        return [
            $required ? 'required' : 'nullable',
            'string',
            'max:'.self::MAX,
            'regex:'.self::PATTERN,
        ];
    }

    public static function messages(): array
    {
        return [
            'name.regex' => "Use letters, numbers, spaces and . ' - only in your name.",
            'name.max' => 'Your name can be up to '.self::MAX.' characters.',
        ];
    }

    /**
     * The word after "Hi" in an email that may reach an unproven address:
     * the first word of the name, letters only, at most 30; "there" when
     * nothing usable is left.
     */
    public static function greeting(?string $name): string
    {
        $first = preg_split('/\s+/u', trim((string) $name), 2)[0] ?? '';

        if ($first === '' || ! preg_match("/^[\\p{L}\\p{M}'’-]+$/u", $first)) {
            return 'there';
        }

        return mb_substr($first, 0, 30);
    }
}
