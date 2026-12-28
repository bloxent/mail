<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Pterodactyl\Models\User;

/** What everybody can decide for themselves: whether letters to many reach them. */
final class MineController
{
    public function show(Request $request): JsonResponse
    {
        return new JsonResponse(['off' => Off::is($request->user()), 'address' => $request->user()->email]);
    }

    public function save(Request $request): JsonResponse
    {
        Off::set($request->user(), $request->boolean('off'));

        return $this->show($request);
    }

    /** The link in a letter. Opening it only shows a page: programs that look at every link of a letter would else switch it off for people. */
    public function link(string $person, string $sign): Response
    {
        return self::page($person, $sign, null);
    }

    /** The press on that page, and the button mail programs show beside a letter. */
    public function press(Request $request, string $person, string $sign): Response
    {
        return self::page($person, $sign, $request->input('to') !== 'on');
    }

    private static function page(string $person, string $sign, ?bool $off): Response
    {
        $user = Off::fits($person, $sign) ? User::query()->where('uuid', $person)->first() : null;
        if ($user !== null && $off !== null) {
            Off::set($user, $off);
        }
        $language = Catalog::language($user->language ?? substr((string) request()->getPreferredLanguage(Catalog::LANGUAGES), 0, 2));
        $state = $user === null ? 'wrong' : (Off::is($user) ? 'off' : 'on');

        return new Response(view('ext-mail::off', ['say' => fn (string $key): string => Say::in($language, "off.$key"), 'language' => $language, 'state' => $state, 'fresh' => $off === null, 'c' => Look::palette(Look::kept()), 'name' => (string) config('app.name'), 'home' => Values::site()]), $user === null ? 404 : 200,
            ['X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store']);
    }
}
