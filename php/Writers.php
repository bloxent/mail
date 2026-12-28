<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\User;

/** Who may write letters: every administrator, or only those somebody of them named. */
final class Writers
{
    /** @return list<int> empty: every administrator */
    public static function kept(): array
    {
        return array_map(intval(...), json_decode((string) DB::table('mailx_kept')->where('name', 'writers')->value('value'), true) ?: []);
    }

    public static function may(?User $user): bool
    {
        if ($user === null || ! $user->root_admin) {
            return false;
        }
        $named = self::kept();
        // Were all of those named gone or no longer administrators, nobody could ever write again.
        return $named === [] || in_array($user->id, $named, true) || ! User::query()->whereIn('id', $named)->where('root_admin', true)->exists();
    }

    /** @param list<int> $ids */
    public static function keep(array $ids, User $by): void
    {
        $ids = User::query()->whereIn('id', $ids)->where('root_admin', true)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        throw_if($ids !== [] && ! in_array($by->id, $ids, true), new Refused('not_yourself', 422));
        DB::table('mailx_kept')->updateOrInsert(['name' => 'writers'], ['value' => json_encode(array_values($ids))]);
    }
}
