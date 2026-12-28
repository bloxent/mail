<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Support\Facades\DB;
use Throwable;

/** Every minute, inside the scheduler of the panel: asks only our own tables and hands the work to the queue. */
final class Clock
{
    /** Asked before anything runs. Without a letter on its way, nothing does. */
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => DB::table('mailx_sendings')->whereIn('state', ['planned', 'going'])->exists(), false, false);
    }

    public static function minute(): void
    {
        try {
            $now = time();
            DB::table('mailx_sendings')->where('state', 'planned')->where('plan_at', '<', $now - Sendings::LATE)->update(['state' => 'paused', 'trouble' => 'late']);
            DB::table('mailx_sendings')->where('state', 'planned')->where('plan_at', '<=', $now)->update(['state' => 'going', 'began_at' => $now]);
            // Whoever was "going" when the machine went down: the letter may have arrived. It is not sent a second time by itself.
            DB::table('mailx_to')->where('state', 'going')->where('at', '<', $now - 300)->update(['state' => 'unsure', 'reason' => 'broken_off']);
            if (DB::table('mailx_sendings')->where('state', 'going')->where('hold_until', '<=', $now)->exists()) {
                Step::dispatch();
            }
        } catch (Throwable $problem) {
            // During an update or a removal the tables can be missing.
            logger()->warning('mail: the minute could not be looked at', ['problem' => $problem->getMessage()]);
        }
    }

    /** Once a day: names and addresses are not kept longer than somebody chose. */
    public static function tidy(): void
    {
        try {
            $old = time() - Settings::days() * 86_400;
            DB::table('mailx_sent')->where('at', '<', $old)->limit(100_000)->delete();
            foreach (DB::table('mailx_sendings')->whereIn('state', ['done', 'stopped'])->where('ended_at', '<', $old)->whereNull('counts')->limit(200)->get() as $sending) {
                // The numbers stay, the people go.
                DB::table('mailx_sendings')->where('id', $sending->id)->update(['counts' => json_encode(Sendings::counts($sending))]);
                DB::table('mailx_to')->where('sending_id', $sending->id)->delete();
            }
            Pictures::tidy();
        } catch (Throwable $problem) {
            logger()->warning('mail: old entries could not be cleared', ['problem' => $problem->getMessage()]);
        }
    }
}
