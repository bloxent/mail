<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\User;
use Throwable;

/**
 * A short piece of a letter to many. After a few seconds it makes room: the letters for a new password wait in the same queue. The place
 * of each person is taken in the database before their letter goes out, so nobody gets it twice, whatever breaks off.
 */
final class Step implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 55;

    public int $uniqueFor = 120;

    private const int SECONDS = 15;

    public function __construct()
    {
        // After everything else that waits. The panel's worker looks at this queue last.
        $this->onQueue('low');
    }

    public function handle(): void
    {
        if (! Still::here()) {
            return;
        }
        $lock = Cache::lock('mailx:step', 70);
        if (! $lock->get()) {
            return;
        }
        $more = false;
        try {
            $end = microtime(true) + self::SECONDS;
            while (($more = self::room() > 0 && self::one()) && microtime(true) < $end) {
                // One letter after the other.
            }
        } finally {
            $lock->release();
        }
        $more && self::dispatch();
    }

    /** How many may still go out now. Counted from the list itself, so a restart forgets nothing. */
    public static function room(): int
    {
        $since = fn (int $seconds): int => DB::table('mailx_to')->where('at', '>', time() - $seconds)->count();
        $hour = Settings::hour() - $since(3600);

        return $hour <= 0 ? 0 : min($hour, Settings::minute() - $since(60));
    }

    /** The next letter of the oldest sending. False: nothing to do now. */
    public static function one(): bool
    {
        $sending = DB::table('mailx_sendings')->where('state', 'going')->where('hold_until', '<=', time())->orderBy('began_at')->orderBy('id')->first();
        if ($sending === null) {
            return false;
        }
        // Whoever sent it off has to be somebody who may do so now, not only when they pressed the button.
        if (! Writers::may(User::query()->find($sending->user_id))) {
            self::hold($sending, ['state' => 'paused', 'trouble' => 'author']);

            return true;
        }
        $next = DB::table('mailx_to')->where('sending_id', $sending->id)->where('state', 'waiting')->where('again_at', '<=', time())->orderBy('id')->first();
        if ($next === null) {
            $later = DB::table('mailx_to')->where('sending_id', $sending->id)->where('state', 'waiting')->min('again_at');
            self::hold($sending, $later === null ? ['state' => 'done', 'ended_at' => time(), 'trouble' => null] : ['hold_until' => $later]);

            return true;
        }
        if (DB::table('mailx_to')->where('id', $next->id)->where('state', 'waiting')->update(['state' => 'going', 'at' => time(), 'tries' => $next->tries + 1]) !== 1) {
            return true;
        }
        $who = Sendings::who($sending);
        $user = User::query()->find($next->user_id);
        $left = match (true) {
            $user === null || (string) $user->email === '' => 'gone',
            Off::is($user) => 'off',
            ! Audience::query($who)->where('users.id', $user->id)->exists() => 'other',
            default => null,
        };
        if ($left !== null) {
            self::end($next->id, 'left', $left, null, ['at' => null]);

            return true;
        }
        try {
            $letters = Sendings::letters($sending);
            $language = Catalog::choose(array_keys($letters), $user->language) ?? throw new Refused('nothing_written');
            $off = Off::link($user);
            $painted = Paint::letter(Doc::clean($letters[$language], 'many'), Audience::values($who, $user, $language), Look::kept(), ['off' => $off]);
            Carrier::carry($user, $painted, ['kind' => 'many', 'sending_id' => $sending->id], $off);
        } catch (Throwable $problem) {
            self::trouble($sending, $next, Reason::of($problem));

            return true;
        }
        self::end($next->id, 'sent');
        if ($sending->holds > 0 || $sending->trouble !== null) {
            self::hold($sending, ['holds' => 0, 'trouble' => null]);
        }

        return true;
    }

    private static function trouble(object $sending, object $next, Reason $why): void
    {
        if ($why->whom === 'all') {
            // Nobody would get one now. This person keeps their place, and the whole letter waits, longer each time.
            self::end($next->id, 'waiting', null, null, ['tries' => $next->tries]);
            $holds = $sending->holds + 1;
            self::hold($sending, ['holds' => $holds, 'trouble' => $why->word, 'hold_until' => time() + min(1800, 60 * 2 ** min($holds, 5))] + ($holds >= 10 ? ['state' => 'paused'] : []));

            return;
        }
        if ($why->whom === 'later' && $next->tries < 2) {
            self::end($next->id, 'waiting', $why->word, $why->detail, ['again_at' => time() + 600 * ($next->tries + 1)]);

            return;
        }
        self::end($next->id, $why->whom === 'unsure' ? 'unsure' : 'failed', $why->word, $why->detail);
    }

    /** @param array<string, mixed> $more */
    private static function end(int $row, string $state, ?string $reason = null, ?string $detail = null, array $more = []): void
    {
        DB::table('mailx_to')->where('id', $row)->where('state', 'going')->update(['state' => $state, 'reason' => $reason, 'detail' => $detail, ...$more]);
    }

    /**
     * Only while it is still going: a pause somebody pressed in between stays.
     *
     * @param  array<string, mixed>  $to
     */
    private static function hold(object $sending, array $to): void
    {
        DB::table('mailx_sendings')->where('id', $sending->id)->where('state', 'going')->update($to);
    }
}
