<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\User;

/** Letters to many: from the draft to the last person. Every change of state happens in one step of the database, so two people cannot do it twice. */
final class Sendings
{
    /** A planned letter whose time is over for longer than this is not sent by itself any more: "tonight" may be yesterday. */
    public const int LATE = 6 * 3600;

    public static function find(int $id): object
    {
        return DB::table('mailx_sendings')->where('id', $id)->first() ?? throw new Refused('gone', 404);
    }

    /** @return array<string, array<string, mixed>> */
    public static function letters(object $sending): array
    {
        return json_decode((string) $sending->letters, true) ?: [];
    }

    /** @return array{kind: string, ids: list<int>} */
    public static function who(object $sending): array
    {
        return Audience::clean(json_decode((string) $sending->who, true));
    }

    /**
     * @param  array<mixed>  $letters  by language
     * @return array<string, mixed>
     */
    private static function row(array $letters, mixed $who): array
    {
        $kept = [];
        foreach (Catalog::LANGUAGES as $language) {
            if (is_array($letters[$language] ?? null)) {
                // A draft may be half finished. What is sent has to be whole: that is asked before it goes out.
                $kept[$language] = Doc::clean($letters[$language], 'many', false);
            }
        }
        $first = Catalog::choose(array_keys($kept), 'en');

        return ['letters' => json_encode((object) $kept, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'who' => json_encode(Audience::clean($who), JSON_THROW_ON_ERROR),
            'subject' => $first === null ? '' : mb_substr(implode('', array_map(fn (array $one): string => $one['v'] ?? ($one['f'] ?: '…'), $kept[$first]['subject'])), 0, 300), 'at' => time()];
    }

    /** @param array<mixed> $letters */
    public static function draft(User $by, array $letters, mixed $who): int
    {
        return DB::table('mailx_sendings')->insertGetId([...self::row($letters, $who), 'state' => 'draft', 'user_id' => $by->id, 'by_name' => $by->username]);
    }

    /** @param array<mixed> $letters */
    public static function save(int $id, int $version, array $letters, mixed $who, User $by): void
    {
        $done = DB::table('mailx_sendings')->where('id', $id)->where('state', 'draft')->where('version', $version)->update([...self::row($letters, $who), 'version' => $version + 1, 'user_id' => $by->id, 'by_name' => $by->username]);
        $done === 1 || self::why($id);
    }

    /**
     * The press after which letters go out. The list of people is made here and never grows again: nobody gets it who was not counted.
     */
    public static function send(int $id, int $version, int $count, ?int $at, User $by): void
    {
        $sending = self::find($id);
        throw_if($sending->state !== 'draft' || (int) $sending->version !== $version, new Refused('changed'));
        throw_if($at !== null && ($at < time() - 60 || $at > time() + 366 * 86_400), new Refused('when', 422));
        $letters = self::letters($sending);
        throw_if($letters === [], new Refused('nothing_written', 422));
        foreach ($letters as $language => $letter) {
            try {
                Doc::clean($letter, 'many');
            } catch (Refused $no) {
                throw new Refused($no->getMessage(), 422, [...$no->about, 'language' => $language]);
            }
        }
        $people = Audience::willing(self::who($sending));
        DB::transaction(function () use ($id, $version, $count, $at, $by, $people): void {
            $row = DB::table('mailx_sendings')->where('id', $id)->lockForUpdate()->first();
            throw_if($row === null || $row->state !== 'draft' || (int) $row->version !== $version, new Refused('changed'));
            DB::table('mailx_to')->where('sending_id', $id)->delete();
            DB::table('mailx_to')->insertUsing(['sending_id', 'user_id'], (clone $people)->toBase()->selectRaw('? as sending_id, users.id', [$id]));
            $total = DB::table('mailx_to')->where('sending_id', $id)->count();
            throw_if($total === 0, new Refused('nobody', 422));
            // Somebody pressed a button with a number on it. If that is not the number any more, they are asked again.
            throw_if($total !== $count, new Refused('count', 409, ['count' => $total]));
            DB::table('mailx_sendings')->where('id', $id)->update(['state' => $at === null ? 'going' : 'planned', 'plan_at' => $at, 'began_at' => $at === null ? time() : null, 'total' => $total,
                'version' => $version + 1, 'user_id' => $by->id, 'by_name' => $by->username, 'hold_until' => 0, 'holds' => 0, 'trouble' => null, 'at' => time()]);
        });
        $at === null && Step::dispatch();
    }

    public static function pause(int $id): void
    {
        self::turn($id, ['going', 'planned'], ['state' => 'paused', 'trouble' => null]);
    }

    /** Goes on, now under the name of whoever pressed it. */
    public static function goOn(int $id, User $by): void
    {
        self::turn($id, ['paused', 'going'], ['state' => 'going', 'began_at' => DB::raw('COALESCE(began_at, '.time().')'), 'hold_until' => 0, 'holds' => 0, 'trouble' => null, 'user_id' => $by->id, 'by_name' => $by->username]);
        DB::table('mailx_to')->where('sending_id', $id)->where('state', 'waiting')->update(['again_at' => 0]);
        Step::dispatch();
    }

    public static function stop(int $id): void
    {
        self::turn($id, ['going', 'planned', 'paused'], ['state' => 'stopped', 'ended_at' => time(), 'trouble' => null]);
        DB::table('mailx_to')->where('sending_id', $id)->where('state', 'waiting')->update(['state' => 'left', 'reason' => 'stopped']);
    }

    /** Back to the draft, as long as nobody got it. */
    public static function back(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $row = DB::table('mailx_sendings')->where('id', $id)->lockForUpdate()->first() ?? throw new Refused('gone', 404);
            throw_if(! in_array($row->state, ['planned', 'paused'], true) || DB::table('mailx_to')->where('sending_id', $id)->where('state', '!=', 'waiting')->exists(), new Refused('changed'));
            DB::table('mailx_to')->where('sending_id', $id)->delete();
            DB::table('mailx_sendings')->where('id', $id)->update(['state' => 'draft', 'plan_at' => null, 'began_at' => null, 'total' => 0, 'trouble' => null, 'version' => $row->version + 1]);
        });
    }

    public static function delete(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $row = DB::table('mailx_sendings')->where('id', $id)->lockForUpdate()->first() ?? throw new Refused('gone', 404);
            throw_unless(in_array($row->state, ['draft', 'stopped', 'done'], true), new Refused('changed'));
            DB::table('mailx_to')->where('sending_id', $id)->delete();
            DB::table('mailx_sendings')->where('id', $id)->delete();
        });
    }

    /** Once more to one person, or to all it failed for. Whoever has it already is not among them. */
    public static function again(int $id, ?int $person, User $by): int
    {
        $sending = self::find($id);
        throw_unless(in_array($sending->state, ['going', 'paused', 'done'], true), new Refused('changed'));
        $many = DB::table('mailx_to')->where('sending_id', $id)
            ->when($person === null, fn ($q) => $q->where('state', 'failed'), fn ($q) => $q->where('user_id', $person)->whereIn('state', ['failed', 'unsure']))
            ->update(['state' => 'waiting', 'reason' => null, 'detail' => null, 'tries' => 0, 'again_at' => 0]);
        throw_if($many === 0, new Refused('changed'));
        DB::table('mailx_sendings')->where('id', $id)->update(['state' => 'going', 'ended_at' => null, 'counts' => null, 'hold_until' => 0, 'holds' => 0, 'trouble' => null, 'user_id' => $by->id, 'by_name' => $by->username]);
        Step::dispatch();

        return $many;
    }

    /** @return array<string, int> */
    public static function counts(object $sending): array
    {
        if ($sending->counts !== null) {
            return json_decode((string) $sending->counts, true) ?: [];
        }

        return DB::table('mailx_to')->where('sending_id', $sending->id)->groupBy('state')->selectRaw('state, COUNT(*) as many')->pluck('many', 'state')->map(fn (mixed $many): int => (int) $many)->all();
    }

    /**
     * @param  list<string>  $from
     * @param  array<string, mixed>  $to
     */
    private static function turn(int $id, array $from, array $to): void
    {
        DB::table('mailx_sendings')->where('id', $id)->whereIn('state', $from)->update([...$to, 'version' => DB::raw('version + 1')]) === 1 || self::why($id);
    }

    private static function why(int $id): never
    {
        self::find($id);
        throw new Refused('changed');
    }
}
