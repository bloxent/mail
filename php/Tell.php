<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Throwable;

/** The letters the panel itself does not have: a backup that failed, a server suspended or moved. Only those somebody switched on. */
final class Tell implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 40;

    public int $backoff = 120;

    public function __construct(private readonly string $kind, private readonly string $server, private readonly ?string $backup, private readonly string $nid) {}

    public static function about(OperationCompleted $event): void
    {
        $kind = match (true) {
            $event->operation === 'backup' && ! $event->successful => 'backup_failed',
            $event->operation === 'suspend' && $event->successful => 'suspended',
            $event->operation === 'unsuspend' && $event->successful => 'unsuspended',
            $event->operation === 'transfer' && $event->successful => 'transferred',
            default => null,
        };
        if ($kind === null || ! Own::on($kind)) {
            return;
        }
        // A schedule can make a backup every minute: one letter an hour says as much.
        if ($kind === 'backup_failed' && ! Cache::add("mailx:told:$event->serverUuid", 1, 3600)) {
            return;
        }
        self::dispatch($kind, $event->serverUuid, $kind === 'backup_failed' ? $event->resourceUuid : null, (string) Str::uuid());
    }

    public function handle(): void
    {
        $server = Server::query()->with(['user', 'allocation', 'node.location', 'egg'])->where('uuid', $this->server)->first();
        $written = Own::on($this->kind) ? Own::written($this->kind) : [];
        if ($server === null || $server->user === null || $written === [] || ! Still::here()) {
            return;
        }
        $language = Catalog::choose(array_keys($written), $server->user->language) ?? 'en';
        $painted = Paint::letter(Doc::clean($written[$language], $this->kind), Values::of($server->user, [$server], $language, $this->backup === null ? [] : self::backup($this->backup, $language)), Look::kept());
        try {
            Carrier::carry($server->user, $painted, ['kind' => $this->kind, 'server' => $server->uuid, 'about' => Doc::line($server->name, 191), 'nid' => $this->nid]);
        } catch (Throwable $problem) {
            // Taken by the mail server without an answer: rather one letter that may be missing than the same one three times.
            throw_if(Reason::of($problem)->whom !== 'unsure', $problem);
        }
    }

    /** @return array<string, string|null> */
    public static function backup(string $uuid, string $language): array
    {
        $backup = Backup::query()->withTrashed()->where('uuid', $uuid)->first();

        return ['backup_name' => $backup === null ? null : Values::name((string) $backup->name), 'backup_time' => $backup?->created_at === null ? null : Values::date($backup->created_at->getTimestamp(), $language, true)];
    }
}
