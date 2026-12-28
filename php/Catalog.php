<?php

declare(strict_types=1);

namespace Mailx;

use Pterodactyl\Notifications\AccountCreated;
use Pterodactyl\Notifications\AddedToServer;
use Pterodactyl\Notifications\MailTested;
use Pterodactyl\Notifications\RemovedFromServer;
use Pterodactyl\Notifications\SendPasswordReset;
use Pterodactyl\Notifications\ServerInstalled;

/** The letters we know: what is known in each of them, where its button can lead, and what must not be missing. */
final class Catalog
{
    public const array LANGUAGES = ['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh'];

    /** The letters of the panel itself: all there are in Pterodactyl 2.0. */
    public const array PANEL = [
        SendPasswordReset::class => 'password',
        AccountCreated::class => 'account',
        AddedToServer::class => 'added',
        RemovedFromServer::class => 'removed',
        ServerInstalled::class => 'installed',
        MailTested::class => 'test',
    ];

    /** Letters the panel does not have. They go out when the owner switches them on. */
    public const array OURS = ['backup_failed', 'suspended', 'unsuspended', 'transferred'];

    private const array PERSON = ['person_name', 'person_username', 'person_email', 'panel_name', 'panel_address', 'today'];

    private const array SERVER = ['server_name', 'server_address', 'server_node', 'server_location', 'server_game', 'server_end', 'server_backup'];

    /** @return array<string, array{group: string, values: list<string>, links: list<string>, must: string|null}> */
    public static function all(): array
    {
        static $all = null;

        return $all ??= [
            'password' => ['group' => 'panel', 'values' => self::PERSON, 'links' => ['reset'], 'must' => 'reset'],
            'account' => ['group' => 'panel', 'values' => self::PERSON, 'links' => ['setup', 'panel'], 'must' => 'setup'],
            'added' => ['group' => 'panel', 'values' => [...self::PERSON, ...self::SERVER], 'links' => ['server', 'panel'], 'must' => null],
            // The person has no right to this server any more: only its name is said, as in the panel's own letter.
            'removed' => ['group' => 'panel', 'values' => [...self::PERSON, 'server_name'], 'links' => ['panel'], 'must' => null],
            'installed' => ['group' => 'panel', 'values' => [...self::PERSON, ...self::SERVER], 'links' => ['server', 'panel'], 'must' => null],
            'test' => ['group' => 'panel', 'values' => self::PERSON, 'links' => ['panel'], 'must' => null],
            'backup_failed' => ['group' => 'ours', 'values' => [...self::PERSON, ...self::SERVER, 'backup_name', 'backup_time'], 'links' => ['backups', 'server', 'panel'], 'must' => null],
            'suspended' => ['group' => 'ours', 'values' => [...self::PERSON, ...self::SERVER], 'links' => ['server', 'panel'], 'must' => null],
            'unsuspended' => ['group' => 'ours', 'values' => [...self::PERSON, ...self::SERVER], 'links' => ['server', 'panel'], 'must' => null],
            'transferred' => ['group' => 'ours', 'values' => [...self::PERSON, ...self::SERVER], 'links' => ['server', 'panel'], 'must' => null],
            'many' => ['group' => 'many', 'values' => [...self::PERSON, ...self::SERVER], 'links' => ['server', 'panel', 'account'], 'must' => null],
        ];
    }

    /** @return array{group: string, values: list<string>, links: list<string>, must: string|null} */
    public static function of(string $kind): array
    {
        return self::all()[$kind] ?? throw new Refused('gone', 404);
    }

    /** Letters with words of their own in every language, everything but the letters to many. */
    public static function own(string $kind): void
    {
        throw_if(self::of($kind)['group'] === 'many', new Refused('gone', 404));
    }

    public static function language(?string $language): string
    {
        $short = strtolower(substr((string) $language, 0, 2));

        return in_array($short, self::LANGUAGES, true) ? $short : 'en';
    }

    /**
     * Which of the written languages somebody reads: their own, else English, else the first one written.
     *
     * @param  list<string>  $written
     */
    public static function choose(array $written, ?string $language): ?string
    {
        $short = strtolower(substr((string) $language, 0, 2));

        return match (true) {
            in_array($short, $written, true) => $short,
            in_array('en', $written, true) => 'en',
            default => array_values(array_intersect(self::LANGUAGES, $written))[0] ?? null,
        };
    }
}
