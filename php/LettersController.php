<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** The letters of the panel in own words, and what every letter needs while it is written: the pictures of it and a test to oneself. */
final class LettersController
{
    use Doors;

    public function index(Request $request): JsonResponse
    {
        $user = $this->writer($request);
        $switches = DB::table('mailx_kinds')->get()->keyBy('kind');
        $written = DB::table('mailx_letters')->get(['kind', 'lang', 'version', 'by_name', 'at'])->groupBy('kind');
        $look = Look::kept();

        return new JsonResponse([
            'kinds' => collect(Catalog::all())->except('many')->map(fn (array $of, string $kind): array => ['id' => $kind, ...$of, 'on' => (bool) ($switches[$kind]->on ?? false),
                'fault' => $switches[$kind]->fault ?? null, 'fault_at' => $switches[$kind]->fault_at ?? null,
                'languages' => ($written[$kind] ?? collect())->map(fn (object $one): array => ['lang' => $one->lang, 'at' => $one->at, 'by' => $one->by_name])->values()])->values(),
            'many' => ['id' => 'many', ...Catalog::of('many')],
            'languages' => Catalog::LANGUAGES,
            'others' => Post::known(),
            'colours' => Look::palette($look),
            'roost' => Look::roost(),
            'all' => $look['all'],
            'head' => ['logo' => $look['logo'], 'wide' => $look['logo_wide'], 'name' => $look['name'], 'align' => $look['align']],
            // What stands at the end of a letter that has no footer of its own.
            'footers' => collect(Catalog::LANGUAGES)->mapWithKeys(fn (string $one): array => [$one => implode('', array_map(fn (array $piece): string => $piece['v'] ?? Values::of($user, [], $one)->get($piece['k']) ?? $piece['f'],
                $look['footer'][$one] ?? $look['footer']['en'] ?? [['v' => Say::in($one, 'letter.footer', ['name' => (string) config('app.name')])]]))]),
            // What is said for a value nobody knows, to begin with.
            'falls' => collect(Catalog::LANGUAGES)->mapWithKeys(fn (string $one): array => [$one => (object) Say::part($one, 'start.unknown')]),
            'from' => ['address' => (string) config('mail.from.address'), 'name' => (string) config('mail.from.name')],
            'me' => ['email' => $user->email, 'language' => Catalog::language($user->language)],
            'zone' => (string) config('app.timezone', 'UTC'),
        ]);
    }

    public function show(Request $request, string $kind): JsonResponse
    {
        $this->writer($request);
        Catalog::own($kind);

        return new JsonResponse(['on' => Own::on($kind), 'letters' => (object) DB::table('mailx_letters')->where('kind', $kind)->get()->keyBy('lang')
            ->map(fn (object $one): array => ['doc' => json_decode((string) $one->doc, true), 'version' => $one->version, 'at' => $one->at, 'by' => $one->by_name])->all()]);
    }

    /** The words to begin with, in the language asked for. */
    public function start(Request $request, string $kind, string $language): JsonResponse
    {
        $this->writer($request);
        throw_unless(in_array($language, Catalog::LANGUAGES, true), new Refused('gone', 404));

        return new JsonResponse(['doc' => Doc::start($kind, $language)]);
    }

    public function save(Request $request, string $kind, string $language): JsonResponse
    {
        $user = $this->writer($request);
        Catalog::own($kind);
        throw_unless(in_array($language, Catalog::LANGUAGES, true), new Refused('gone', 404));
        $doc = json_encode(Doc::clean($this->given($request, 'doc'), $kind), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $version = $request->integer('version');
        // Two people at once: the second one is told, and nothing of the first is lost.
        $done = $version === 0
            ? DB::table('mailx_letters')->insertOrIgnore(['kind' => $kind, 'lang' => $language, 'doc' => $doc, 'version' => 1, 'by_name' => $user->username, 'at' => time()])
            : DB::table('mailx_letters')->where('kind', $kind)->where('lang', $language)->where('version', $version)->update(['doc' => $doc, 'version' => $version + 1, 'by_name' => $user->username, 'at' => time()]);
        throw_if($done !== 1, new Refused('changed'));
        DB::table('mailx_kinds')->where('kind', $kind)->update(['fault' => null, 'fault_at' => null]);
        $this->note('letter', ['letter' => $kind, 'language' => $language]);

        return new JsonResponse(['version' => $version + 1]);
    }

    public function drop(Request $request, string $kind, string $language): JsonResponse
    {
        $this->writer($request);
        Catalog::own($kind);
        DB::transaction(function () use ($kind, $language): void {
            throw_if(DB::table('mailx_letters')->where('kind', $kind)->where('lang', $language)->delete() !== 1, new Refused('changed'));
            // Without a written word left there is nothing that could be switched on.
            DB::table('mailx_letters')->where('kind', $kind)->exists() || DB::table('mailx_kinds')->where('kind', $kind)->update(['on' => false]);
        });
        $this->note('drop', ['letter' => $kind, 'language' => $language]);

        return new JsonResponse(['on' => Own::on($kind)]);
    }

    public function switch(Request $request, string $kind): JsonResponse
    {
        $this->writer($request);
        Catalog::own($kind);
        Own::switch($kind, $on = $request->boolean('on'));
        $this->note($on ? 'on' : 'off', ['letter' => $kind]);

        return new JsonResponse(['on' => $on]);
    }

    /** How the panel itself writes it. */
    public function original(Request $request, string $kind): JsonResponse
    {
        $user = $this->writer($request);
        Catalog::own($kind);

        return new JsonResponse(['html' => Post::original($kind, $user, $this->example($request, $user))]);
    }

    /** The letter as the mail programs will show it, all ways at once. */
    public function preview(Request $request): JsonResponse
    {
        $user = $this->writer($request);
        $kind = (string) $request->input('kind', 'many');
        $language = Catalog::language($request->input('language'));
        $doc = Doc::clean($this->given($request, 'doc'), $kind, false);
        $server = $this->example($request, $user);
        $look = $request->has('look') ? [...Look::kept(), ...Look::clean($this->given($request, 'look'))] : Look::kept();
        $values = $this->values($kind, $user, $server, $language);
        $more = $kind === 'many' ? ['off' => Values::site().'/extensions/mail/off/...'] : [];
        $draw = fn (string $scheme, bool $rtl, ?array $in = null, ?Values $of = null): Painted => Paint::letter($in ?? $doc, $of ?? $values, $look, [...$more, 'inline' => true, 'scheme' => $scheme, 'rtl' => $rtl]);
        $arabic = $language === 'ar';
        // Beside it the letter in the other direction: the one somebody wrote for it, else the same words.
        $other = is_array($request->input('other')) ? Doc::clean($this->given($request, 'other'), $kind, false) : null;
        $turned = $arabic ? 'en' : 'ar';
        $letter = $draw('light', $arabic);

        return new JsonResponse([
            'light' => $letter->html, 'dark' => $draw('dark', $arabic)->html, 'turned' => $draw('light', ! $arabic, $other, $this->values($kind, $user, $server, $turned))->html,
            'subject' => $letter->subject, 'plain' => $letter->plain,
            'values' => (object) array_intersect_key($values->all(), array_flip(Catalog::of($kind)['values'])),
            'server' => $server === null ? null : ['id' => $server->id, 'name' => $server->name],
        ]);
    }

    private function values(string $kind, User $user, ?Server $server, string $language): Values
    {
        $of = Catalog::of($kind);
        $extra = [];
        if ($kind === 'backup_failed') {
            $last = $server === null ? null : Backup::query()->where('server_id', $server->id)->orderByDesc('id')->value('uuid');
            $extra = $last === null ? [] : Tell::backup((string) $last, $language);
        }

        return Values::of($user, $server !== null && in_array('server_name', $of['values'], true) ? [$server] : [], $language, $extra,
            // Links with a key in them are made when somebody asks for a new password, not here: this one leads to that page.
            ['reset' => Values::site().'/auth/password', 'setup' => Values::site().'/auth/password']);
    }

    /** A letter to whoever writes it, now. The answer of the mail server is the answer of the page. */
    public function test(Request $request): JsonResponse
    {
        $user = $this->writer($request);
        $kind = (string) $request->input('kind', 'many');
        $language = Catalog::language($request->input('language'));
        $doc = Doc::clean($this->given($request, 'doc'), $kind);
        $painted = Paint::letter($doc, $this->values($kind, $user, $this->example($request, $user), $language), Look::kept(), $kind === 'many' ? ['off' => Off::link($user)] : []);
        $painted = new Painted(mb_substr(Say::in($language, 'letter.test', ['subject' => $painted->subject]), 0, 250), $painted->html, $painted->plain, $painted->pictures);
        try {
            Carrier::carry($user, $painted, ['kind' => $kind === 'many' ? 'many_test' : $kind, 'about' => null], wait: 10);
        } catch (Throwable $problem) {
            $why = Reason::of($problem);
            throw new Refused("reason.$why->word", 409, ['detail' => (string) $why->detail]);
        }

        return new JsonResponse(['to' => $user->email]);
    }

    public function find(Request $request): JsonResponse
    {
        $this->writer($request);

        return new JsonResponse(['found' => Audience::find((string) $request->query('kind'), Doc::line($request->query('q'), 100))]);
    }
}
