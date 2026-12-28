<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What every address of the admin area asks first. */
trait Doors
{
    private function writer(Request $request): User
    {
        $user = $request->user();
        throw_unless(Writers::may($user), new AuthorizationException);

        return $user;
    }

    /**
     * Part of what was sent, as it was sent. The panel takes the blanks off both ends of every word it is given, and "Hello " in front of
     * a name would stick to it.
     *
     * @return array<mixed>
     */
    private function given(Request $request, string $key): array
    {
        $all = json_decode($request->getContent(), true);

        return is_array($all) && is_array($all[$key] ?? null) ? $all[$key] : [];
    }

    /** @param array<string, string|int> $names */
    private function note(string $what, array $names = []): void
    {
        // The log keeps words, not the short names of our letters.
        if (isset($names['letter'])) {
            $names['letter'] = Say::in(Catalog::language(request()->user()?->language), "ui.kind.{$names['letter']}.name");
        }
        Activity::event("admin:mail.$what")->withRequestMetadata()->property($names)->log();
    }

    /** The server that stands in the letter while it is written: the chosen one, one of the writer, or any. */
    private function example(Request $request, User $user): ?Server
    {
        $with = ['allocation', 'node.location', 'egg', 'user'];
        $asked = $request->integer('server');

        return ($asked > 0 ? Server::query()->with($with)->find($asked) : null)
            ?? Server::query()->with($with)->where('owner_id', $user->id)->orderBy('id')->first()
            ?? Server::query()->with($with)->orderBy('id')->first();
    }
}
