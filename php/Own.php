<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Support\Facades\DB;

/** The letters somebody wrote here, and which of them are switched on. */
final class Own
{
    /** @return array<string, array<string, mixed>> the written ones, by language */
    public static function written(string $kind): array
    {
        return DB::table('mailx_letters')->where('kind', $kind)->get()->keyBy('lang')->map(fn (object $row): array => (array) json_decode((string) $row->doc, true, 32, JSON_THROW_ON_ERROR))->all();
    }

    public static function on(string $kind): bool
    {
        return DB::table('mailx_kinds')->where('kind', $kind)->where('on', true)->exists();
    }

    public static function switch(string $kind, bool $on): void
    {
        throw_if($on && ! DB::table('mailx_letters')->where('kind', $kind)->exists(), new Refused('nothing_written'));
        DB::table('mailx_kinds')->updateOrInsert(['kind' => $kind], ['on' => $on, 'fault' => null, 'fault_at' => null]);
    }

    /** The own words could not be used. The page says so; the letter itself went out with the panel's. */
    public static function fault(string $kind, string $why): void
    {
        rescue(fn () => DB::table('mailx_kinds')->where('kind', $kind)->update(['fault' => mb_substr($why, 0, 300), 'fault_at' => time()]), report: false);
    }
}
