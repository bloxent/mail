<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\User;

/** Who does not want letters to many. The link in each such letter needs no sign-in: it is signed, and can do nothing but this. */
final class Off
{
    public static function link(User $user): string
    {
        return Values::site()."/extensions/mail/off/$user->uuid/".self::sign($user->uuid);
    }

    public static function fits(string $uuid, string $sign): bool
    {
        return hash_equals(self::sign($uuid), $sign);
    }

    private static function sign(string $uuid): string
    {
        return substr(hash_hmac('sha256', "mailx off $uuid", (string) config('app.key')), 0, 40);
    }

    public static function is(User $user): bool
    {
        return DB::table('mailx_off')->where('user_id', $user->id)->exists();
    }

    public static function set(User $user, bool $off): void
    {
        $off ? DB::table('mailx_off')->insertOrIgnore(['user_id' => $user->id, 'at' => time()]) : DB::table('mailx_off')->where('user_id', $user->id)->delete();
    }
}
