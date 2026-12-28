<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Notifications\AccountCreated;
use Pterodactyl\Notifications\AddedToServer;
use Pterodactyl\Notifications\RemovedFromServer;
use Pterodactyl\Notifications\SendPasswordReset;
use Pterodactyl\Notifications\ServerInstalled;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Listens while the panel sends a letter. The panel has written its own one completely by then: if anything here goes wrong, that is the
 * one that goes out. Nothing in this class may ever throw.
 */
final class Post
{
    /** Marks letters this extension sends itself: they are finished, and written down where they are sent. */
    public const string OURS = '__mailx';

    /** @var array<string, array{to: mixed, what: Notification}> */
    private static array $now = [];

    /** @var array<int, array{object, int|null}> letters that were begun: the message itself, held so that its number stays its own, and its row */
    private static array $rows = [];

    public static function notifying(NotificationSending $event): void
    {
        if ($event->channel === 'mail') {
            // One at a time in a process; whatever was left is over.
            self::$now = [(string) $event->notification->id => ['to' => $event->notifiable, 'what' => $event->notification]];
        }
    }

    public static function sending(MessageSending $event): void
    {
        if (isset($event->data[self::OURS]) || ! Still::here()) {
            return;
        }
        $held = self::$now[(string) ($event->data['__laravel_notification_id'] ?? '')] ?? null;
        $own = false;
        $about = null;
        try {
            $about = self::about($event->data, $held);
            $own = self::dress($event, $about);
        } catch (Throwable $problem) {
            report($problem);
            if ($about !== null && $about['kind'] !== 'other') {
                Own::fault($about['kind'], $problem instanceof Refused ? $problem->getMessage() : Reason::safe($problem->getMessage()));
            }
        }
        rescue(function () use ($event, $held, $about, $own): void {
            $user = $about['user'] ?? null;
            $row = Journal::begin([
                'kind' => $about['kind'] ?? 'other',
                'source' => $about['source'] ?? null,
                'user_id' => $user?->id,
                'address' => implode(', ', array_map(fn ($one): string => $one->getAddress(), $event->message->getTo())),
                'server' => $about['server_uuid'] ?? null,
                'about' => $about['server_name'] ?? null,
                'own' => $own,
                'nid' => $held === null ? null : (string) $held['what']->id,
            ]);
            if (is_object($message = $event->data['message'] ?? null)) {
                self::$rows[spl_object_id($message)] = [$message, $row];
            }
        });
    }

    public static function sent(MessageSent $event): void
    {
        $message = $event->data['message'] ?? null;
        if (is_object($message) && isset(self::$rows[spl_object_id($message)])) {
            Journal::sent(self::$rows[spl_object_id($message)][1]);
            unset(self::$rows[spl_object_id($message)]);
        }
    }

    public static function failed(NotificationFailed $event): void
    {
        $problem = $event->data['exception'] ?? null;
        if ($event->channel === 'mail') {
            self::over($problem instanceof Throwable ? $problem : null);
        }
    }

    public static function broke(JobExceptionOccurred $event): void
    {
        self::over($event->exception);
    }

    /** Whatever was begun in this process and never ended did not go out. */
    public static function over(?Throwable $problem = null): void
    {
        $rows = self::$rows;
        self::$rows = [];
        foreach ($rows as [, $row]) {
            Journal::failed($row, $problem === null ? null : Reason::of($problem));
        }
    }

    /**
     * Which letter this is, to whom, and about which server.
     *
     * @param  array<string, mixed>  $data
     * @param  array{to: mixed, what: Notification}|null  $held
     * @return array{kind: string, source: string|null, user: User|null, what: Notification|null, server: Server|null, server_uuid: string|null, server_name: string|null}
     */
    private static function about(array $data, ?array $held): array
    {
        $class = $data['__laravel_notification'] ?? $data['__laravel_mailable'] ?? null;
        $what = $held['what'] ?? null;
        $user = ($held['to'] ?? null) instanceof User ? $held['to'] : null;
        $kind = Catalog::PANEL[$class] ?? 'other';
        if ($user === null && ($held['to'] ?? null) instanceof AnonymousNotifiable && is_string($to = $held['to']->routeNotificationFor('mail'))) {
            $user = User::query()->where('email', $to)->first();
        }
        $server = match (true) {
            $what instanceof AddedToServer => Server::query()->where('uuidShort', $what->server['uuidShort'] ?? '')->first(),
            $what instanceof ServerInstalled => $what->server,
            default => null,
        };
        $name = $server->name ?? ($what instanceof RemovedFromServer ? $what->server['name'] : null);

        return ['kind' => $kind, 'source' => $kind === 'other' && is_string($class) ? self::source($class) : null, 'user' => $user, 'what' => $what,
            'server' => $server, 'server_uuid' => $server?->uuid, 'server_name' => $name === null ? null : Doc::line($name, 191)];
    }

    /** The extension a class belongs to. */
    private static function source(string $class): string
    {
        foreach (app(ExtensionRepository::class)->enabled() as $one) {
            foreach (array_keys($one->autoload) as $space) {
                if (str_starts_with($class, $space)) {
                    return $one->id;
                }
            }
        }

        return class_basename($class);
    }

    /** @param array<string, mixed> $about */
    private static function dress(MessageSending $event, array $about): bool
    {
        $kind = $about['kind'];
        $url = is_string($event->data['actionUrl'] ?? null) ? $event->data['actionUrl'] : '';
        // An account made with a password has no link to set one up. Our letter is about that link, so the panel's goes out.
        $must = $kind === 'other' ? null : Catalog::of($kind)['must'];
        if ($kind !== 'other' && ($must === null || $url !== '') && Own::on($kind)) {
            $written = Own::written($kind);
            $language = Catalog::choose(array_keys($written), $about['user']?->language);
            throw_if($language === null, new RuntimeException('Nothing is written.'));
            $painted = Paint::letter(Doc::clean($written[$language], $kind), self::values($about, $language, $url === '' ? null : $url), Look::kept());
            // The one thing such a letter is for has to be in it, in both forms.
            throw_if($must !== null && ! (str_contains($painted->html, 'href="'.Paint::e($url).'"') && str_contains($painted->plain, $url)), new RuntimeException('The link is missing.'));
            $painted->into($event->message);

            return true;
        }
        $look = Look::kept();
        if ($look['all'] && ($letter = Frame::letter($event->data, (string) $event->message->getSubject())) !== null) {
            Paint::letter($letter, Values::of($about['user'], [], Catalog::language($about['what']?->locale ?? $about['user']?->language)), $look)->into($event->message);
        }

        return false;
    }

    /** @param array<string, mixed> $about */
    private static function values(array $about, string $language, ?string $url): Values
    {
        $what = $about['what'];

        return Values::of($about['user'], $about['server'] === null ? [] : [$about['server']], $language,
            $about['server'] === null && $about['server_name'] !== null ? ['server_name' => Values::name($about['server_name'])] : [],
            match (true) {
                $what instanceof SendPasswordReset => ['reset' => $url],
                $what instanceof AccountCreated => ['setup' => $url],
                default => [],
            });
    }

    /** For the page: how the panel itself writes this letter, with made-up links. */
    public static function original(string $kind, User $user, ?Server $server): string
    {
        $class = array_search($kind, Catalog::PANEL, true);
        throw_if($class === false, new Refused('gone', 404));
        $facts = ['user' => $user->name, 'name' => $server->name ?? 'Survival', 'uuidShort' => $server->uuidShort ?? '00000000'];
        $what = match ($kind) {
            'password' => new SendPasswordReset('example'),
            'account' => new AccountCreated($user, 'example'),
            'added', 'removed' => new $class($facts),
            'installed' => tap(new ServerInstalled, function (ServerInstalled $one) use ($user, $server): void {
                $one->user = $user;
                $one->server = $server ?? new Server(['name' => 'Survival']);
            }),
            default => new $class($user),
        };

        return (string) $what->toMail($user)->render();
    }

    /** Whether anything was ever switched on: without it, only the list of what was sent is kept. */
    public static function known(): array
    {
        return DB::table('mailx_sent')->where('kind', 'other')->whereNotNull('source')->groupBy('source')->selectRaw('source, COUNT(*) as many, MAX(at) as at')->orderByDesc('at')->limit(30)->get()->all();
    }
}
