<?php

declare(strict_types=1);

namespace Mailx;

use Pterodactyl\Services\Extensions\ExtensionSettings;

final class Settings
{
    private static function number(string $key, int $usual, int $least, int $most): int
    {
        return max($least, min($most, (int) (new ExtensionSettings('mail')->get($key) ?? $usual)));
    }

    public static function minute(): int
    {
        return self::number('minute', 20, 1, 300);
    }

    public static function hour(): int
    {
        return self::number('hour', 300, 1, 20_000);
    }

    public static function days(): int
    {
        return self::number('days', 30, 1, 365);
    }
}
