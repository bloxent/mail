<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Support\Facades\DB;

/**
 * The list "Sent": to whom, which letter, when, and whether the mail server took it. It never holds what a letter said, no link and no
 * subject of letters that are not ours, because codes and links to sign in stand there.
 */
final class Journal
{
    /** @param array{kind: string, source?: ?string, user_id?: ?int, address: string, server?: ?string, about?: ?string, sending_id?: ?int, own?: bool, nid?: ?string} $what */
    public static function begin(array $what): ?int
    {
        return rescue(function () use ($what): int {
            $what['address'] = mb_substr($what['address'], 0, 191);
            // The queue tries a letter up to three times: that is one letter in the list, with the number of tries.
            if (($what['nid'] ?? null) !== null && ($old = DB::table('mailx_sent')->where('nid', $what['nid'])->where('address', $what['address'])->first(['id'])) !== null) {
                DB::table('mailx_sent')->where('id', $old->id)->update(['state' => 'begun', 'reason' => null, 'detail' => null, 'own' => $what['own'] ?? false, 'tries' => DB::raw('LEAST(tries + 1, 250)'), 'at' => time()]);

                return (int) $old->id;
            }

            return DB::table('mailx_sent')->insertGetId([...$what, 'state' => 'begun', 'at' => time()]);
        }, null);
    }

    public static function sent(?int $row): void
    {
        $row === null || rescue(fn () => DB::table('mailx_sent')->where('id', $row)->update(['state' => 'sent', 'reason' => null, 'detail' => null, 'at' => time()]));
    }

    public static function failed(?int $row, ?Reason $why): void
    {
        $row === null || rescue(fn () => DB::table('mailx_sent')->where('id', $row)->where('state', 'begun')->update(['state' => $why?->whom === 'unsure' ? 'unsure' : 'failed', 'reason' => $why->word ?? 'unknown', 'detail' => $why?->detail, 'at' => time()]));
    }
}
