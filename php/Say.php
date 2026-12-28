<?php

declare(strict_types=1);

namespace Mailx;

/** Words of ours in a language that is not the one of the request: a letter speaks the language of whoever gets it. */
final class Say
{
    /** @param array<string, string|int> $names */
    public static function in(string $language, string $key, array $names = []): string
    {
        $words = trans("ext-mail::$key", $names, $language);

        return is_string($words) ? $words : $key;
    }

    /** @return array<string, mixed> */
    public static function part(string $language, string $key): array
    {
        $words = trans("ext-mail::$key", [], $language);

        return is_array($words) ? $words : [];
    }
}
