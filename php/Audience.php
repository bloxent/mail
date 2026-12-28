<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Who gets a letter to many. The same question is asked for the list on the page, for the confirmed list, and once more for each person right before their letter. */
final class Audience
{
    public const array KINDS = ['all', 'admins', 'owners', 'node', 'egg', 'location', 'none', 'people'];

    /**
     * @return array{kind: string, ids: list<int>}
     */
    public static function clean(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $kind = in_array($raw['kind'] ?? null, self::KINDS, true) ? $raw['kind'] : 'all';
        $ids = in_array($kind, ['node', 'egg', 'location', 'people'], true) ? array_values(array_unique(array_filter(array_map(intval(...), array_filter((array) ($raw['ids'] ?? []), is_numeric(...))), fn (int $one): bool => $one > 0))) : [];
        throw_if(count($ids) > 500, new Refused('long', 422));

        return ['kind' => $kind, 'ids' => $ids];
    }

    /**
     * @param  array{kind: string, ids: list<int>}  $who
     * @return Builder<User>
     */
    public static function query(array $who): Builder
    {
        $people = User::query()->where('users.email', '!=', '');

        return match ($who['kind']) {
            'all' => $people,
            'admins' => $people->where('users.root_admin', true),
            'people' => $people->whereIn('users.id', $who['ids']),
            // Neither a server of their own nor one they help with.
            'none' => $people->whereNotIn('users.id', DB::table('servers')->select('owner_id'))->whereNotIn('users.id', DB::table('subusers')->select('user_id')),
            default => $people->whereIn('users.id', self::servers($who)->select('servers.owner_id')->toBase()),
        };
    }

    /**
     * The servers this letter is about.
     *
     * @param  array{kind: string, ids: list<int>}  $who
     * @return Builder<Server>
     */
    public static function servers(array $who): Builder
    {
        $servers = Server::query();

        return match ($who['kind']) {
            'node' => $servers->whereIn('servers.node_id', $who['ids']),
            'egg' => $servers->whereIn('servers.egg_id', $who['ids']),
            'location' => $servers->whereIn('servers.node_id', Node::query()->whereIn('location_id', $who['ids'])->select('id')),
            default => $servers,
        };
    }

    /**
     * @param  array{kind: string, ids: list<int>}  $who
     * @return Builder<User>
     */
    public static function willing(array $who): Builder
    {
        return self::query($who)->whereNotIn('users.id', DB::table('mailx_off')->select('user_id'));
    }

    /**
     * @param  array{kind: string, ids: list<int>}  $who
     */
    public static function values(array $who, User $user, string $language): Values
    {
        $mine = self::servers($who)->where('servers.owner_id', $user->id);

        return Values::of($user, (clone $mine)->with(['allocation', 'node.location', 'egg'])->orderBy('servers.id')->limit(Values::SERVERS)->get()->all(), $language, total: $mine->count());
    }

    /**
     * What can be chosen, by its name.
     *
     * @return list<array{id: int, name: string, more: string|null}>
     */
    public static function find(string $kind, string $asked): array
    {
        $like = '%'.addcslashes($asked, '%_\\').'%';

        return match ($kind) {
            'node' => Node::query()->where('name', 'like', $like)->orderBy('name')->limit(50)->get()->map(fn (Node $one): array => ['id' => $one->id, 'name' => $one->name, 'more' => null])->all(),
            'egg' => Egg::query()->where('name', 'like', $like)->orderBy('name')->limit(50)->get()->map(fn (Egg $one): array => ['id' => $one->id, 'name' => (string) $one->name, 'more' => null])->all(),
            'location' => Location::query()->where(fn ($q) => $q->where('short', 'like', $like)->orWhere('long', 'like', $like))->orderBy('short')->limit(50)->get()->map(fn (Location $one): array => ['id' => $one->id, 'name' => $one->short, 'more' => $one->long ?: null])->all(),
            'server' => Server::query()->with('user')->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('uuidShort', 'like', $like))->orderBy('name')->limit(30)->get()->map(fn (Server $one): array => ['id' => $one->id, 'name' => $one->name, 'more' => $one->user?->username])->all(),
            'people' => self::search(User::query(), $asked)->orderBy('username')->limit(30)->get()->map(fn (User $one): array => ['id' => $one->id, 'name' => $one->username, 'more' => $one->email])->all(),
            default => throw new Refused('gone', 404),
        };
    }

    /**
     * The names of what was chosen, for the list of sendings.
     *
     * @param  array{kind: string, ids: list<int>}  $who
     * @return list<array{id: int, name: string}>
     */
    public static function names(array $who): array
    {
        $names = match ($who['kind']) {
            'node' => Node::query()->whereIn('id', $who['ids'])->pluck('name', 'id'),
            'egg' => Egg::query()->whereIn('id', $who['ids'])->pluck('name', 'id'),
            'location' => Location::query()->whereIn('id', $who['ids'])->pluck('short', 'id'),
            'people' => User::query()->whereIn('id', $who['ids'])->pluck('username', 'id'),
            default => collect(),
        };

        return array_values(array_map(fn (int $id): array => ['id' => $id, 'name' => (string) ($names[$id] ?? "#$id")], $who['ids']));
    }

    /**
     * @param  Builder<User>  $people
     * @return Builder<User>
     */
    public static function search(Builder $people, string $asked): Builder
    {
        if ($asked === '') {
            return $people;
        }
        $like = '%'.addcslashes($asked, '%_\\').'%';

        return $people->where(fn ($q) => $q->where('users.username', 'like', $like)->orWhere('users.email', 'like', $like)->orWhere('users.name_first', 'like', $like)->orWhere('users.name_last', 'like', $like));
    }
}
