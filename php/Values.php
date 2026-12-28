<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use IntlDateFormatter;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;

/** What the panel knows about the person and the servers of one letter, in the language of that person. What it does not know stays null. */
final class Values
{
    /** So many servers of one person are named; the rest is counted. */
    public const int SERVERS = 10;

    /**
     * @param  array<string, string|null>  $known
     * @param  array<string, string|null>  $links
     * @param  list<array<string, string|null>>  $servers  each server by itself, for a list of facts
     */
    private function __construct(public readonly string $language, private array $known, private array $links, public readonly array $servers, public readonly int $more) {}

    /**
     * @param  list<Server>  $servers
     * @param  array<string, string|null>  $extra
     * @param  array<string, string|null>  $links
     */
    public static function of(?User $user, array $servers, string $language, array $extra = [], array $links = [], int $total = 0): self
    {
        $each = array_map(fn (Server $one): array => self::server($one, $language), array_slice($servers, 0, self::SERVERS));
        $known = [
            'person_name' => $user === null ? null : (self::name(trim("$user->name_first $user->name_last")) ?: self::name((string) $user->username)),
            'person_username' => $user === null ? null : self::name((string) $user->username),
            'person_email' => $user === null ? null : Doc::line($user->email, 191),
            'panel_name' => self::name((string) config('app.name')),
            'panel_address' => Doc::line(self::site(), 191),
            'today' => self::date(time(), $language, false),
        ];
        $count = max($total, count($servers));
        foreach (array_keys($each[0] ?? []) as $key) {
            $all = array_values(array_unique(array_filter(array_column($each, $key))));
            // Dates belong to one server: said without its name they would be a riddle.
            $known[$key] = match (true) {
                $all === [] => null,
                in_array($key, ['server_end', 'server_backup'], true) => count($each) === 1 && $count === 1 ? $all[0] : null,
                default => self::listed(array_slice($all, 0, 5), $language, $key === 'server_name' ? max(0, $count - 5) : 0),
            };
        }

        return new self($language, array_map(fn (?string $one): ?string => $one === '' ? null : $one, [...$known, ...$extra]), [
            'panel' => self::site(),
            'account' => self::site().'/account',
            ...($count === 1 && $servers !== [] ? self::linksTo($servers[0]) : []),
            ...$links,
        ], $each, max(0, $count - count($each)));
    }

    /** @return array<string, string> */
    public static function linksTo(Server $server): array
    {
        return ['server' => self::site()."/server/$server->uuidShort", 'backups' => self::site()."/server/$server->uuidShort/backups"];
    }

    public static function site(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public function get(string $key): ?string
    {
        return $this->known[$key] ?? null;
    }

    /** Where a button leads. With several servers in one letter it leads to the list of them. */
    public function link(string $key): ?string
    {
        return $this->links[$key] ?? ($key === 'server' && $this->servers !== [] ? $this->links['panel'] : null);
    }

    /** @return array<string, string|null> */
    public function all(): array
    {
        return $this->known;
    }

    /** @return array<string, string|null> */
    private static function server(Server $server, string $language): array
    {
        $allocation = $server->allocation;
        $host = $allocation === null ? null : (string) ($allocation->ip_alias ?: $allocation->ip);

        return [
            'server_name' => self::name((string) $server->name),
            'server_address' => $host === null ? null : Doc::line((str_contains($host, ':') ? "[$host]" : $host).":$allocation->port", 191),
            'server_node' => self::name((string) $server->node?->name),
            'server_location' => self::name((string) ($server->node?->location?->long ?: $server->node?->location?->short)),
            'server_game' => self::name((string) $server->egg?->name),
            'server_end' => ($end = self::ends($server)) === null ? null : self::date($end, $language, false),
            'server_backup' => ($last = $server->backups()->where('is_successful', true)->max('completed_at')) === null ? null : self::date(Carbon::parse((string) $last, (string) config('app.timezone', 'UTC'))->getTimestamp(), $language, true),
        ];
    }

    /** The end date, if our Shop or Fleet keeps one. Neither of them has to be there. */
    private static function ends(Server $server): ?int
    {
        $has = fn (string $id): bool => app(ExtensionRepository::class)->isAvailable($id);

        return rescue(function () use ($server, $has): ?int {
            $end = $has('shop') ? DB::table('shop_orders')->where('server_id', $server->id)->whereNull('ended_at')->max('ends_at') : null;
            $end ??= $has('fleet') ? DB::table('fleetx_ends')->where('server_id', $server->id)->where('status', '!=', 'lifted')->value('ends_at') : null;

            return $end === null ? null : (int) $end;
        }, null, false);
    }

    /**
     * A name somebody chose. Mail programs make links out of anything that looks like an address: a server called "www.example.test" must
     * not become one, so a sign nobody sees stands after its dots.
     */
    public static function name(string $name): string
    {
        $name = Doc::line($name, 191);

        return preg_match('~://|www\.|[\w-]\.[a-z]{2,}~iu', $name) === 1 ? (string) preg_replace('~([.:/@])(?=\S)~u', "$1\u{2060}", $name) : $name;
    }

    public static function date(int $at, string $language, bool $time): string
    {
        $zone = (string) config('app.timezone', 'UTC');
        // Arabic with the digits addresses and prices have too.
        $format = new IntlDateFormatter($language === 'ar' ? 'ar@numbers=latn' : ($language === 'en' ? 'en-GB' : $language), IntlDateFormatter::LONG, $time ? IntlDateFormatter::SHORT : IntlDateFormatter::NONE, $zone);
        $said = $format->format($at);

        return $said === false ? gmdate($time ? 'Y-m-d H:i' : 'Y-m-d', $at) : $said.($time ? ' '.new \DateTimeImmutable("@$at")->setTimezone(new \DateTimeZone($zone))->format('T') : '');
    }

    /** @param list<string> $all */
    public static function listed(array $all, string $language, int $more = 0): string
    {
        $text = implode(['ar' => '، ', 'zh' => '、'][$language] ?? ', ', $all);

        return $more > 0 ? Say::in($language, 'letter.more', ['names' => $text, 'count' => $more]) : $text;
    }
}
