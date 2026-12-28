<?php

declare(strict_types=1);

namespace Mailx;

use Closure;

/**
 * Whether we may work right now. The panel asks this when it starts. But its worker runs for days, and while the panel answers its nodes
 * nobody asks: in both cases letters go out. So it is asked once more at the letter, and where we are stopped the panel's own goes out untouched.
 */
final class Still
{
    public static function here(): bool
    {
        return rescue(static function (): bool {
            // What a worker found out at its start may be old by now.
            app()->runningInConsole() && app()->forgetInstance('byteprint.without');

            return Closure::bind(static fn (string $folder): bool => ! self::surely($folder, true) && self::another($folder) === null, null, Named::class)(dirname(__DIR__));
        }, true, false);
    }
}
