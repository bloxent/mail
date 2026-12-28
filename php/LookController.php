<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\User;

final class LookController
{
    use Doors;

    public function show(Request $request): JsonResponse
    {
        $this->writer($request);
        $look = Look::kept();

        return new JsonResponse(['look' => [...$look, 'footer' => (object) $look['footer']], 'roost' => Look::roost(), 'colours' => Look::palette($look),
            'footers' => collect(Catalog::LANGUAGES)->mapWithKeys(fn (string $one): array => [$one => Say::in($one, 'letter.footer', ['name' => (string) config('app.name')])]),
            'writers' => User::query()->whereIn('id', Writers::kept())->get(['id', 'username'])->map(fn (User $one): array => ['id' => $one->id, 'name' => $one->username]),
            'administrators' => User::query()->where('root_admin', true)->orderBy('username')->limit(200)->get(['id', 'username'])->map(fn (User $one): array => ['id' => $one->id, 'name' => $one->username])]);
    }

    public function save(Request $request): JsonResponse
    {
        $this->writer($request);
        $look = Look::clean($this->given($request, 'look'));
        $version = $request->integer('version');
        $value = json_encode($look, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $done = $version === 0
            ? DB::table('mailx_kept')->insertOrIgnore(['name' => 'look', 'value' => $value, 'version' => 1])
            : DB::table('mailx_kept')->where('name', 'look')->where('version', $version)->update(['value' => $value, 'version' => $version + 1]);
        throw_if($done !== 1, new Refused('changed'));
        $this->note('look');

        return $this->show($request);
    }

    public function writers(Request $request): JsonResponse
    {
        $user = $this->writer($request);
        Writers::keep(array_map(intval(...), array_filter((array) $request->input('ids', []), is_numeric(...))), $user);
        $this->note('writers');

        return $this->show($request);
    }

    public function take(Request $request): JsonResponse
    {
        $this->writer($request);

        return new JsonResponse(Pictures::take($request->file('picture')), 201);
    }

    /** For the page only. Letters carry their pictures themselves. */
    public function picture(Request $request, int $picture): Response
    {
        $this->writer($request);
        $one = Pictures::find($picture) ?? throw new Refused('gone', 404);

        // Asked for each time, and answered in a word when it is the same: after a new installation the numbers begin again.
        $answer = new Response((string) base64_decode((string) $one->data), 200, ['Content-Type' => $one->mime, 'Cache-Control' => 'private, no-cache', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
        $answer->setEtag((string) $one->hash)->isNotModified($request);

        return $answer;
    }

    public function check(Request $request): JsonResponse
    {
        $this->writer($request);

        return new JsonResponse(['found' => (new Check)->all()]);
    }
}
