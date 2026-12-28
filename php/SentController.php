<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Notifications\AccountCreated;
use Pterodactyl\Notifications\AddedToServer;
use Pterodactyl\Notifications\MailTested;
use Pterodactyl\Notifications\RemovedFromServer;
use Pterodactyl\Notifications\ServerInstalled;
use Throwable;

final class SentController
{
    use Doors;

    private const int PAGE = 50;

    public function index(Request $request): JsonResponse
    {
        $this->writer($request);
        $asked = Doc::line($request->query('q'), 100);
        $like = '%'.addcslashes($asked, '%_\\').'%';
        $kind = (string) $request->query('kind');
        $before = $request->integer('before');
        $rows = DB::table('mailx_sent')->leftJoin('users', 'users.id', '=', 'mailx_sent.user_id')
            ->when($asked !== '', fn ($q) => $q->where(fn ($q) => $q->where('mailx_sent.address', 'like', $like)->orWhere('users.username', 'like', $like)))
            ->when($request->query('state') === 'failed', fn ($q) => $q->whereIn('mailx_sent.state', ['failed', 'unsure']))
            ->when($kind !== '', fn ($q) => $q->where('mailx_sent.kind', $kind))
            ->when($before > 0, fn ($q) => $q->where('mailx_sent.id', '<', $before))
            ->orderByDesc('mailx_sent.id')->limit(self::PAGE + 1)
            ->get(['mailx_sent.*', 'users.username']);

        return new JsonResponse([
            'more' => $rows->count() > self::PAGE,
            'days' => Settings::days(),
            'failed' => DB::table('mailx_sent')->whereIn('state', ['failed', 'unsure'])->where('at', '>', time() - 86_400)->count(),
            'sent' => $rows->take(self::PAGE)->map(fn (object $one): array => ['id' => $one->id, 'kind' => $one->kind, 'source' => $one->source, 'name' => $one->username, 'address' => $one->address, 'about' => $one->about,
                'sending' => $one->sending_id, 'state' => $one->state === 'begun' && $one->at < time() - 300 ? 'unsure' : $one->state, 'reason' => $one->reason, 'detail' => $one->detail, 'tries' => $one->tries, 'own' => (bool) $one->own, 'at' => $one->at,
                'again' => self::can($one)])->values(),
        ]);
    }

    /** What we can write anew. A letter of another extension only that extension can send; what it said is not kept here. */
    private static function can(object $one): bool
    {
        return $one->user_id !== null && $one->state !== 'begun' && match ($one->kind) {
            'password', 'account', 'test' => true,
            'added', 'installed', 'suspended', 'unsuspended', 'transferred', 'backup_failed' => $one->server !== null,
            'removed' => $one->about !== null,
            'many' => in_array($one->state, ['failed', 'unsure'], true) && $one->sending_id !== null,
            default => false,
        };
    }

    public function again(Request $request, int $row): JsonResponse
    {
        $by = $this->writer($request);
        $one = DB::table('mailx_sent')->where('id', $row)->first() ?? throw new Refused('gone', 404);
        throw_unless(self::can($one), new Refused('again_not'));
        $user = User::query()->find($one->user_id) ?? throw new Refused('again_over');
        $server = $one->server === null ? null : Server::query()->where('uuid', $one->server)->first();
        throw_if($one->server !== null && $server === null, new Refused('again_over'));
        $helps = $server !== null && $server->subusers()->where('user_id', $user->id)->exists();
        try {
            match ($one->kind) {
                // The old link was never kept: a new one is made, as if the person had asked again.
                'password' => $user->sendPasswordResetNotification(Password::createToken($user)),
                'account' => $user->notify(new AccountCreated($user, Password::createToken($user))),
                'test' => $user->notifyNow(new MailTested($user)),
                'added' => $helps ? $user->notify(new AddedToServer(['user' => $user->name_first, 'name' => $server->name, 'uuidShort' => $server->uuidShort])) : throw new Refused('again_over'),
                'removed' => $user->notify(new RemovedFromServer(['user' => $user->name_first, 'name' => $one->about])),
                'installed' => $server->owner_id === $user->id ? $user->notify(tap(new ServerInstalled, function (ServerInstalled $new) use ($server, $user): void {
                    $new->server = $server;
                    $new->user = $user;
                })) : throw new Refused('again_over'),
                'many' => Sendings::again((int) $one->sending_id, $user->id, $by),
                default => $server->owner_id === $user->id && Own::on($one->kind) ? Tell::dispatch($one->kind, $server->uuid, null, (string) Str::uuid()) : throw new Refused('again_over'),
            };
        } catch (Refused $no) {
            throw $no;
        } catch (Throwable $problem) {
            $why = Reason::of($problem);
            throw new Refused("reason.$why->word", 409, ['detail' => (string) $why->detail]);
        }
        $this->note('resend', ['name' => $user->username, 'letter' => $one->kind]);

        return new JsonResponse(['done' => true]);
    }
}
