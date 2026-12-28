<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\User;

final class SendingsController
{
    use Doors;

    private const int PAGE = 25;

    public function index(Request $request): JsonResponse
    {
        $this->writer($request);
        $page = max(1, $request->integer('page', 1));
        $all = DB::table('mailx_sendings')->orderByRaw("CASE state WHEN 'going' THEN 0 WHEN 'paused' THEN 1 WHEN 'planned' THEN 2 WHEN 'draft' THEN 3 ELSE 4 END")->orderByDesc('id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)->get();

        return new JsonResponse(['more' => $all->count() > self::PAGE, 'sendings' => $all->take(self::PAGE)->map(self::short(...))->values()]);
    }

    /** @return array<string, mixed> */
    private static function short(object $one): array
    {
        $who = Sendings::who($one);

        return ['id' => $one->id, 'state' => $one->state, 'subject' => $one->subject, 'who' => [...$who, 'names' => Audience::names($who)], 'total' => $one->total, 'version' => $one->version, 'by' => $one->by_name,
            'plan_at' => $one->plan_at, 'began_at' => $one->began_at, 'ended_at' => $one->ended_at, 'hold_until' => $one->hold_until > time() ? $one->hold_until : null, 'trouble' => $one->trouble, 'at' => $one->at,
            'counts' => (object) ($one->state === 'draft' ? [] : Sendings::counts($one)), 'cleared' => $one->counts !== null];
    }

    public function show(Request $request, int $sending): JsonResponse
    {
        $this->writer($request);
        $one = Sendings::find($sending);

        return new JsonResponse([...self::short($one), 'letters' => (object) Sendings::letters($one), 'minute' => Settings::minute(), 'hour' => Settings::hour(), 'full' => $one->state === 'going' && Step::room() <= 0]);
    }

    public function make(Request $request): JsonResponse
    {
        $user = $this->writer($request);

        return new JsonResponse(['id' => Sendings::draft($user, $this->given($request, 'letters'), $request->input('who'))], 201);
    }

    public function copy(Request $request, int $sending): JsonResponse
    {
        $user = $this->writer($request);
        $one = Sendings::find($sending);

        return new JsonResponse(['id' => Sendings::draft($user, Sendings::letters($one), Sendings::who($one))], 201);
    }

    public function save(Request $request, int $sending): JsonResponse
    {
        $user = $this->writer($request);
        Sendings::save($sending, $request->integer('version'), $this->given($request, 'letters'), $request->input('who'), $user);

        return new JsonResponse(['version' => $request->integer('version') + 1]);
    }

    public function drop(Request $request, int $sending): JsonResponse
    {
        $this->writer($request);
        Sendings::delete($sending);
        $this->note('delete');

        return new JsonResponse(['done' => true]);
    }

    /** Who would get it now, with names. */
    public function audience(Request $request): JsonResponse
    {
        $this->writer($request);
        $who = Audience::clean($request->input('who'));
        $page = max(1, $request->integer('page', 1));
        $all = Audience::query($who);
        $people = Audience::search(clone $all, Doc::line($request->input('q'), 100))->orderBy('users.username')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)->get();
        $off = DB::table('mailx_off')->whereIn('user_id', $people->pluck('id'))->pluck('user_id')->flip();

        return new JsonResponse([
            'count' => Audience::willing($who)->count(), 'off' => (clone $all)->count() - Audience::willing($who)->count(), 'more' => $people->count() > self::PAGE,
            'names' => Audience::names($who),
            'people' => $people->take(self::PAGE)->map(fn (User $one): array => ['id' => $one->id, 'name' => $one->username, 'email' => $one->email, 'off' => isset($off[$one->id])])->values(),
        ]);
    }

    public function send(Request $request, int $sending): JsonResponse
    {
        $user = $this->writer($request);
        $at = $request->input('at') === null ? null : $request->integer('at');
        Sendings::send($sending, $request->integer('version'), $request->integer('count'), $at, $user);
        $this->note($at === null ? 'send' : 'plan', ['count' => $request->integer('count')]);

        return $this->show($request, $sending);
    }

    public function turn(Request $request, int $sending, string $to): JsonResponse
    {
        $user = $this->writer($request);
        match ($to) {
            'pause' => Sendings::pause($sending),
            'go' => Sendings::goOn($sending, $user),
            'stop' => Sendings::stop($sending),
            'back' => Sendings::back($sending),
            default => throw new Refused('gone', 404),
        };
        $this->note($to);

        return $this->show($request, $sending);
    }

    /** What became of each person of this letter. */
    public function people(Request $request, int $sending): JsonResponse
    {
        $this->writer($request);
        Sendings::find($sending);
        $page = max(1, $request->integer('page', 1));
        $state = $request->query('state');
        $rows = DB::table('mailx_to')->leftJoin('users', 'users.id', '=', 'mailx_to.user_id')->where('mailx_to.sending_id', $sending)->when(is_string($state) && $state !== '', fn ($q) => $q->where('mailx_to.state', $state))
            ->orderByRaw("CASE mailx_to.state WHEN 'going' THEN 0 WHEN 'failed' THEN 1 WHEN 'unsure' THEN 2 ELSE 3 END")->orderByDesc('mailx_to.at')->orderBy('mailx_to.id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)
            ->get(['mailx_to.user_id', 'users.username', 'users.email', 'mailx_to.state', 'mailx_to.reason', 'mailx_to.detail', 'mailx_to.at', 'mailx_to.again_at', 'mailx_to.tries']);

        return new JsonResponse(['more' => $rows->count() > self::PAGE, 'people' => $rows->take(self::PAGE)->map(fn (object $one): array => ['id' => $one->user_id, 'name' => $one->username, 'email' => $one->email,
            'state' => $one->state, 'reason' => $one->reason, 'detail' => $one->detail, 'at' => $one->at, 'again_at' => $one->state === 'waiting' && $one->again_at > time() ? $one->again_at : null])->values()]);
    }

    public function again(Request $request, int $sending): JsonResponse
    {
        $user = $this->writer($request);
        $many = Sendings::again($sending, $request->integer('person') ?: null, $user);
        $this->note('again', ['count' => $many]);

        return new JsonResponse(['count' => $many]);
    }
}
