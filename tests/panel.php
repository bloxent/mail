<?php

// The extension on a real panel, with a mail server that passes nothing on (catcher.py): tests/run.sh <panel>
// Whatever begins with mxt- and is made here goes away at the end; what stood in our tables before is put back.
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Mailx\Clock;
use Mailx\Doc;
use Mailx\Off;
use Mailx\Post;
use Mailx\Sendings;
use Mailx\Settings;
use Mailx\Step;
use Mailx\Values;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use Pterodactyl\Notifications\AccountCreated;
use Pterodactyl\Notifications\AddedToServer;
use Pterodactyl\Notifications\MailTested;
use Pterodactyl\Notifications\RemovedFromServer;
use Pterodactyl\Notifications\ServerInstalled;

ini_set('memory_limit', '1G');
require '/app/vendor/autoload.php';
require __DIR__.'/own.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$own = getenv('MAILX') ?: null;
if ($own !== null && ! str_starts_with((string) (new ReflectionClass(Doc::class))->getFileName(), $own)) {
    exit("The installed code would be tested, not the one of this folder.\n");
}
set_exception_handler(function (Throwable $problem): void {
    echo $problem, "\n";
    exit(1);
});
$app->instance('request', Request::create((string) config('app.url')));
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});

// Only this process sends to our mail server. Nothing is handed to the panel's worker: $work does the jobs here.
$host = (string) getenv('CATCHER');
$host !== '' || exit("CATCHER is not set.\n");
$post = function (string $to, int $port = 2525): void {
    config(['mail.default' => 'mailxtest', 'mail.from.address' => 'hello@larkhost.example.test', 'mail.mailers.mailxtest' => ['transport' => 'smtp', 'host' => $to, 'port' => $port, 'username' => '', 'password' => '', 'timeout' => null]]);
    Mail::purge();
    Mail::purge('mailxtest');
};
$post($host);
config(['queue.default' => 'nothing', 'queue.connections.nothing' => ['driver' => 'null']]);
$tell = function (string $line) use ($host): string {
    $to = fsockopen($host, 2526, timeout: 5) ?: throw new RuntimeException('The mail server of the test is not there.');
    stream_set_timeout($to, 10);
    fwrite($to, "$line\n");
    $answer = (string) stream_get_contents($to);
    fclose($to);

    return $answer;
};
$mode = function (string $rules) use ($tell): void {
    $tell("mode $rules");
    Mail::purge('mailxtest');
};
/** @return list<array<string, mixed>> the letters that arrived since the last question */
$take = fn (): array => json_decode($tell('take'), true);
$now = function (callable $do): void {
    config(['queue.default' => 'sync']);
    try {
        $do();
    } finally {
        config(['queue.default' => 'nothing']);
    }
};

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
    }
};
$last = null;
$call = function (?User $user, string $method, string $address, array $body = [], array $files = []) use ($app, $kernel, &$last): int {
    $app->forgetScopedInstances();
    $request = $files ? Request::create($address, $method, $body, files: $files, server: ['HTTP_ACCEPT' => 'application/json'])
        : Request::create($address, $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body, JSON_PRESERVE_ZERO_FRACTION));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $user && $app['auth']->guard('web')->setUser($user->fresh());
    // Our own limits are looked at once, below. Here they would only make us wait.
    foreach (['see', 'do', 'out', 'mine'] as $name) {
        $user && RateLimiter::clear("mail-$name".sha1((string) $user->getAuthIdentifier()));
    }
    $last = $kernel->handle($request);
    if ($last->getStatusCode() === 429 && $last->headers->has('Retry-After')) {
        $pause = min(61, (int) $last->headers->get('Retry-After', '60'));
        echo "waited {$pause} s for the request limit ($address)\n";
        sleep($pause + 1);
        $last = $kernel->handle($request);
    }
    if ($last->getStatusCode() >= 500) {
        echo "$method $address: ", substr((string) $last->getContent(), 0, 900), "\n";
    }

    return $last->getStatusCode();
};
$ask = fn (?User $user, string $method, string $path, array $body = [], array $files = []): int => $call($user, $method, "/api/admin/extensions/mail$path", $body, $files);
$json = function (?string $key = null) use (&$last): mixed {
    return data_get(json_decode((string) $last->getContent(), true), $key);
};

$tables = ['kinds', 'letters', 'kept', 'pictures', 'sendings', 'to', 'sent', 'off'];
$was = [];
foreach ($tables as $table) {
    $was[$table] = DB::table("mailx_$table")->get()->map(fn (object $row): array => (array) $row)->all();
    DB::table("mailx_$table")->delete();
}
$clean = function () use ($tables, $was): void {
    foreach (Server::query()->where('name', 'like', 'mxt-%')->get() as $one) {
        DB::table('subusers')->where('server_id', $one->id)->delete();
        DB::table('backups')->where('server_id', $one->id)->delete();
        DB::table('servers')->where('id', $one->id)->delete();
    }
    DB::table('allocations')->where('notes', 'mxt')->delete();
    $people = DB::table('users')->where('username', 'like', 'mxt-%')->pluck('id');
    DB::table('activity_log_subjects')->whereIn('activity_log_id', DB::table('activity_logs')->whereIn('actor_id', $people)->select('id'))->delete();
    DB::table('activity_logs')->whereIn('actor_id', $people)->delete();
    DB::table('users')->whereIn('id', $people)->delete();
    DB::table('password_resets')->where('email', 'like', 'mxt-%')->delete();
    foreach ($tables as $table) {
        DB::table("mailx_$table")->delete();
        foreach (array_chunk($was[$table], 100) as $rows) {
            DB::table("mailx_$table")->insert($rows);
        }
    }
    foreach (glob('/tmp/mxt*') ?: [] as $file) {
        is_file($file) && unlink($file);
    }
};
$person = function (string $name, bool $admin = false, string $language = 'en'): User {
    $user = (new User)->forceFill(['uuid' => (string) Str::uuid(), 'username' => "mxt-$name", 'email' => "mxt-$name@example.test", 'name_first' => ucfirst($name), 'name_last' => 'Test', 'password' => bcrypt(Str::random(20)), 'language' => $language, 'root_admin' => $admin]);
    $user->saveQuietly();

    return $user;
};
$t = fn (string $words): array => [['v' => $words]];
$letter = fn (string $subject, string $words = 'Hello'): array => ['subject' => $t($subject), 'pre' => [], 'blocks' => [['type' => 'text', 'align' => 'start', 'text' => $t($words)]]];
$work = function (int $most = 60): void {
    for ($n = 0; $n < $most && Step::room() > 0 && Step::one(); $n++) {
        // One letter after the other, as the queue does it.
    }
};
$logged = fn (string $what): bool => DB::table('activity_logs')->where('event', "admin:mail.$what")->exists();

try {
    $base = Server::query()->with('allocation')->first() ?? throw new RuntimeException('This panel has no server to take as an example.');
    $boss = $person('boss', true);
    $chief = $person('chief', true);
    $mira = $person('mira', language: 'de');
    $omar = $person('omar', language: 'ar');
    $lea = $person('lea', language: 'fr');
    $sam = $person('sam');
    $make = function (string $name, User $owner, int $port) use ($base): Server {
        $place = Allocation::query()->forceCreate(['node_id' => $base->node_id, 'ip' => '10.99.99.99', 'ip_alias' => 'play.example.test', 'port' => $port, 'notes' => 'mxt']);
        $one = $base->replicate(['uuid', 'uuidShort', 'external_id']);
        $one->forceFill(['uuid' => $uuid = (string) Str::uuid(), 'uuidShort' => substr($uuid, 0, 8), 'name' => $name, 'owner_id' => $owner->id, 'allocation_id' => $place->id, 'status' => null])->saveQuietly();
        $place->forceFill(['server_id' => $one->id])->saveQuietly();

        return $one->fresh();
    };
    $evil = $make('mxt-<script>alert(1)</script>', $mira, 40101);
    $calm = $make('mxt-Nightfall', $omar, 40102);
    $second = $make('mxt-Harbour', $omar, 40103);
    $take();
    $mode('ok');

    // Every address, for whoever may, for people, and for nobody.
    $routes = [['GET', ''], ['GET', '/letters/password'], ['GET', '/letters/password/original'], ['GET', '/letters/password/en/start'], ['GET', '/find'], ['GET', '/sendings'], ['GET', '/sendings/1'], ['GET', '/sendings/1/people'], ['GET', '/sent'], ['GET', '/look'], ['GET', '/pictures/1'],
        ['POST', '/preview'], ['POST', '/audience'], ['PUT', '/letters/password/en'], ['DELETE', '/letters/password/en'], ['POST', '/letters/password/switch'], ['POST', '/sendings'], ['PUT', '/sendings/1'], ['DELETE', '/sendings/1'], ['POST', '/sendings/1/copy'], ['POST', '/sendings/1/send'],
        ['POST', '/sendings/1/again'], ['POST', '/sendings/1/pause'], ['POST', '/sendings/1/go'], ['POST', '/sendings/1/stop'], ['POST', '/sendings/1/back'], ['PUT', '/look'], ['PUT', '/writers'], ['POST', '/pictures'], ['POST', '/sent/1/again'], ['POST', '/test'], ['POST', '/check']];
    $listed = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($one): bool => str_starts_with($one->uri(), 'api/admin/extensions/mail'))->count();
    DB::table('mailx_kept')->insert(['name' => 'writers', 'value' => json_encode([$boss->id])]);
    foreach ($routes as [$method, $path]) {
        $is("nobody $method $path", 401, $ask(null, $method, $path));
        $is("person $method $path", 403, $ask($mira, $method, $path));
        $is("an administrator who may not write $method $path", 403, $ask($chief, $method, $path));
    }
    $is('every address was asked', 0, $listed === 0 ? 0 : max(0, $listed - count($routes)));
    DB::table('mailx_kept')->delete();
    $is('nothing was written by those', [0, 0, 0], [DB::table('mailx_letters')->count(), DB::table('mailx_sendings')->count(), count($take())]);

    // What the page begins with
    $is('setup', [200, 10, false], [$ask($boss, 'GET', ''), count($json('kinds')), collect($json('kinds'))->contains('on', true)]);
    foreach (['password', 'account', 'added', 'removed', 'installed', 'test', 'backup_failed', 'suspended', 'unsuspended', 'transferred'] as $kind) {
        $is("start $kind", 200, $ask($boss, 'GET', "/letters/$kind/ar/start"));
        $start = $json('doc');
        $is("preview $kind", [200, true, true, true], [$ask($boss, 'POST', '/preview', ['kind' => $kind, 'language' => 'ar', 'doc' => $start, 'server' => $calm->id]), str_contains((string) $json('light'), 'dir="rtl"'), str_contains((string) $json('turned'), 'dir="ltr"'), $json('dark') !== $json('light')]);
        in_array($kind, ['backup_failed', 'suspended', 'unsuspended', 'transferred'], true) || $is("original $kind", [200, true], [$ask($boss, 'GET', "/letters/$kind/original"), str_contains((string) $json('html'), '<html')]);
    }
    $is('no such letter', [404, 404, 404], [$ask($boss, 'GET', '/letters/nothing'), $ask($boss, 'GET', '/letters/many'), $ask($boss, 'GET', '/letters/password/xx/start')]);
    $is('a half letter can be looked at', 200, $ask($boss, 'POST', '/preview', ['kind' => 'many', 'language' => 'en', 'doc' => ['subject' => [], 'blocks' => [['type' => 'button']]]]));
    foreach (['server' => 'Nightfall', 'node' => '', 'egg' => '', 'location' => '', 'people' => 'mxt-omar'] as $what => $q) {
        $is("find $what", [200, true], [$ask($boss, 'GET', '/find', ['kind' => $what, 'q' => $q]), count($json('found')) > 0]);
    }
    $is('find nonsense', [404, 200], [$ask($boss, 'GET', '/find', ['kind' => 'x']), $ask($boss, 'GET', '/find', ['kind' => 'people', 'q' => "%'_\\"])]);

    // The panel's letters as long as nothing is switched on: the same to the last sign as without us
    $letters = [
        'password' => fn () => $mira->sendPasswordResetNotification('tokentokentoken'),
        'account' => fn () => $mira->notify(new AccountCreated($mira, 'tokentokentoken')),
        'added' => fn () => $mira->notify(new AddedToServer(['user' => 'Mira', 'name' => $calm->name, 'uuidShort' => $calm->uuidShort])),
        'removed' => fn () => $mira->notify(new RemovedFromServer(['user' => 'Mira', 'name' => $calm->name])),
        'installed' => fn () => $omar->notifyNow(tap(new ServerInstalled, function (ServerInstalled $one) use ($calm, $omar): void {
            $one->server = $calm;
            $one->user = $omar;
        })),
        'test' => fn () => \Illuminate\Support\Facades\Notification::route('mail', $mira->email)->notify(new MailTested($mira)),
    ];
    $bare = fn (array $one): array => array_intersect_key($one, array_flip(['to', 'subject', 'html', 'plain', 'types']));
    $events = app('events');
    $plain = [];
    foreach ($letters as $kind => $go) {
        $now($go);
        $with = $take();
        $quiet = clone $events;
        foreach ([Illuminate\Mail\Events\MessageSending::class, Illuminate\Mail\Events\MessageSent::class, Illuminate\Notifications\Events\NotificationSending::class] as $what) {
            $quiet->forget($what);
        }
        Mail::mailer()->alwaysFrom(config('mail.from.address'), config('mail.from.name'));
        (new ReflectionProperty(Illuminate\Mail\Mailer::class, 'events'))->setValue(Mail::mailer(), $quiet);
        $now($go);
        $without = $take();
        Mail::purge('mailxtest');
        $is("$kind goes out untouched", [1, 1, true], [count($with), count($without), $with && $without && $bare($with[0]) === $bare($without[0])]);
        $plain[$kind] = $with[0] ?? null;
        $is("$kind is in the list", ['sent', 0], array_values((array) (DB::table('mailx_sent')->where('kind', $kind)->orderByDesc('id')->first(['state', 'own']) ?? [])));
    }
    $is('no key and no link is kept', false, (bool) preg_match('/tokentoken|https?:/', (string) json_encode(DB::table('mailx_sent')->get())));

    // Written and switched on, one by one
    foreach (['password', 'account', 'added', 'removed', 'installed', 'test'] as $kind) {
        $is("switching on without words: $kind", 409, $ask($boss, 'POST', "/letters/$kind/switch", ['on' => true]));
        $ask($boss, 'GET', "/letters/$kind/en/start");
        $start = $json('doc');
        $start['subject'][] = ['v' => ' (ours)'];
        $is("save $kind", [200, 1], [$ask($boss, 'PUT', "/letters/$kind/en", ['doc' => $start, 'version' => 0]), $json('version')]);
        $now($letters[$kind]);
        $is("$kind is still the panel's", $plain[$kind]['subject'] ?? '', $take()[0]['subject'] ?? null);
        $is("switch on $kind", 200, $ask($boss, 'POST', "/letters/$kind/switch", ['on' => true]));
        $now($letters[$kind]);
        $got = $take();
        $is("$kind in our words", [1, true, ['multipart/alternative', 'text/plain', 'text/html']], [count($got), str_ends_with((string) ($got[0]['subject'] ?? ''), '(ours)'), $got[0]['types'] ?? null]);
        $is("$kind goes to the same person", $plain[$kind]['to'] ?? '', $got[0]['to'] ?? null);
        if (in_array($kind, ['password', 'account'], true)) {
            preg_match('~https?://\S+tokentokentoken[^\s"<)]*~', $plain[$kind]['plain'], $link);
            $is("$kind has the link of the panel, in both forms", [true, true], [str_contains($got[0]['html'], htmlspecialchars($link[0])), str_contains($got[0]['plain'], $link[0])]);
        }
        if ($kind === 'installed') {
            $is('it leads to exactly this server', true, str_contains($got[0]['html'], "/server/$calm->uuidShort\"") && str_contains($got[0]['plain'], 'play.example.test:40102'));
        }
        $is("switch off $kind", 200, $ask($boss, 'POST', "/letters/$kind/switch", ['on' => false]));
        $now($letters[$kind]);
        $back = $take();
        $is("$kind is the panel's again", true, $back && $bare($back[0]) === $bare($plain[$kind]));
        $ask($boss, 'POST', "/letters/$kind/switch", ['on' => true]);
    }
    $is('an account without a link keeps the letter of the panel', true, (function () use ($now, $mira, $take): bool {
        $now(fn () => $mira->notify(new AccountCreated($mira)));

        return ! str_contains((string) ($take()[0]['subject'] ?? '(ours)'), '(ours)') && DB::table('mailx_kinds')->where('kind', 'account')->value('fault') === null;
    })());

    // The language of whoever gets it
    $is('save in German', 200, $ask($boss, 'PUT', '/letters/added/de', ['doc' => $letter('Hallo Test'), 'version' => 0]));
    $now(fn () => $mira->notify(new AddedToServer(['user' => 'x', 'name' => $evil->name, 'uuidShort' => $evil->uuidShort])));
    $now(fn () => $lea->notify(new AddedToServer(['user' => 'x', 'name' => $evil->name, 'uuidShort' => $evil->uuidShort])));
    [$one, $two] = [...$take(), [], []];
    $is('German for one, English for the other', ['Hallo Test', true], [$one['subject'] ?? null, str_ends_with($two['subject'] ?? '', '(ours)')]);
    $is('a name with markup stays a name', [false, true], [str_contains($two['html'] ?? '<script', '<script'), str_contains($two['html'] ?? '', '&lt;script&gt;')]);

    // Two people at once
    $is('somebody else was faster', [409, 'changed'], [$ask($chief, 'PUT', '/letters/added/de', ['doc' => $letter('B'), 'version' => 0]), $json('stop')]);
    $is('the right version', [200, 2], [$ask($chief, 'PUT', '/letters/added/de', ['doc' => $letter('B'), 'version' => 1]), $json('version')]);
    $is('the old version', 409, $ask($boss, 'PUT', '/letters/added/de', ['doc' => $letter('C'), 'version' => 1]));
    $is('delete one language', [200, true], [$ask($boss, 'DELETE', '/letters/added/de'), $json('on')]);
    $is('delete it again', 409, $ask($boss, 'DELETE', '/letters/added/de'));
    $is('delete the last one', [200, false], [$ask($boss, 'DELETE', '/letters/added/en'), $json('on')]);
    $is('a password letter without its button', [422, 'must_reset'], [$ask($boss, 'PUT', '/letters/password/fr', ['doc' => $letter('x'), 'version' => 0]), $json('stop')]);
    $is('nonsense as a letter', 422, $ask($boss, 'PUT', '/letters/test/fr', ['doc' => 'x', 'version' => 0]));

    // A broken letter of ours: the password still arrives, in the words of the panel, and the page says so
    $good = DB::table('mailx_letters')->where('kind', 'password')->value('doc');
    foreach (['not json' => '{', 'no button' => json_encode($letter('broken')), 'a picture that is gone' => json_encode([...json_decode($good, true), 'blocks' => [...json_decode($good, true)['blocks'], ['type' => 'picture', 'picture' => 999999, 'wide' => 50]]])] as $how => $doc) {
        DB::table('mailx_letters')->where('kind', 'password')->update(['doc' => $doc]);
        $now($letters['password']);
        $got = $take();
        $is("broken, $how", [1, true, true], [count($got), $bare($got[0]) === $bare($plain['password']), DB::table('mailx_kinds')->where('kind', 'password')->value('fault') !== null]);
    }
    Illuminate\Support\Facades\Schema::rename('mailx_letters', 'mailx_letters_away');
    $now($letters['password']);
    Illuminate\Support\Facades\Schema::rename('mailx_letters_away', 'mailx_letters');
    $is('without our tables', true, $bare($take()[0] ?? ['to' => 0]) === $bare($plain['password']));
    Illuminate\Support\Facades\Schema::rename('mailx_sent', 'mailx_sent_away');
    DB::table('mailx_letters')->where('kind', 'password')->update(['doc' => $good]);
    $now($letters['password']);
    Illuminate\Support\Facades\Schema::rename('mailx_sent_away', 'mailx_sent');
    $is('without the list of what was sent', 1, count($take()));
    if ($own !== null) {
        // One of ours without our name: all of them stand still, and the letters are the panel's.
        mkdir('/tmp/mailx-named');
        file_put_contents('/tmp/mailx-named/fingerprint.json', '{"project": "Bloxent"}');
        file_put_contents('/tmp/mailx-named/LICENSE', 'x');
        file_put_contents('/tmp/mailx-named/extension.json', '{}');
        $before = DB::table('mailx_sent')->count();
        $now($letters['password']);
        $is('stopped: the letter is the panel\'s', [true, $before], [$bare($take()[0] ?? ['to' => 0]) === $bare($plain['password']), DB::table('mailx_sent')->count()]);
        array_map(unlink(...), glob('/tmp/mailx-named/*'));
        rmdir('/tmp/mailx-named');
        $now($letters['password']);
        $is('with the name back', true, str_ends_with($take()[0]['subject'] ?? '', '(ours)'));
    }

    // The mail server refuses a letter of the panel: the list says why
    foreach (['away' => 'away', 'gone' => 'address', 'sender' => 'sender', 'refuse' => 'refused', 'busy' => 'busy', 'lost' => 'no_answer', 'later' => 'later'] as $how => $why) {
        $mode($how);
        try {
            $now($letters['password']);
        } catch (Throwable) {
            // The panel's own job fails, as it always did.
        }
        $row = DB::table('mailx_sent')->where('kind', 'password')->orderByDesc('id')->first();
        $is("the panel's letter, $how", [$how === 'lost' ? 'unsure' : 'failed', $why], [$row->state, $row->reason]);
        $is("$how: no link in the reason", 0, preg_match('~https?:|abcdefghijklmn~', (string) $row->detail));
    }
    $mode('ok');
    $take();
    $is('the list', [200, true, 'address'], [$ask($boss, 'GET', '/sent', ['state' => 'failed']), $json('failed') > 0, collect($json('sent'))->firstWhere('reason', 'address')['reason'] ?? null]);
    $is('the list, looked through', [200, 0, 200, true], [$ask($boss, 'GET', '/sent', ['q' => 'nobody-at-all']), count($json('sent')), $ask($boss, 'GET', '/sent', ['q' => 'mxt-omar', 'kind' => 'installed']), count($json('sent')) > 0]);

    // Once more: a new link, nothing of the old one
    $row = DB::table('mailx_sent')->where('kind', 'password')->where('reason', 'address')->value('id');
    $now(fn () => $is('a password letter again', 200, $ask($boss, 'POST', "/sent/$row/again")));
    $got = $take();
    $is('with a link made anew', [1, false], [count($got), str_contains((string) ($got[0]['plain'] ?? 'tokentoken'), 'tokentoken')]);
    preg_match('~/auth/password/reset/([0-9a-f]+)~', (string) ($got[0]['plain'] ?? ''), $key);
    $is('and that link is a real one', true, isset($key[1]) && Password::tokenExists($mira->fresh(), $key[1]));
    $row = DB::table('mailx_sent')->where('kind', 'added')->where('user_id', $mira->id)->orderByDesc('id')->value('id');
    $is('added, but not any more', [409, 'again_over'], [$ask($boss, 'POST', "/sent/$row/again"), $json('stop')]);
    $row = DB::table('mailx_sent')->where('kind', 'installed')->orderByDesc('id')->value('id');
    $now(fn () => $is('installed again', 200, $ask($boss, 'POST', "/sent/$row/again")));
    $is('it arrived', 1, count($take()));
    $row = DB::table('mailx_sent')->insertGetId(['kind' => 'other', 'source' => 'shop', 'user_id' => $mira->id, 'address' => $mira->email, 'state' => 'failed', 'at' => time()]);
    $is('a letter of others cannot be sent again', [409, 'again_not', 404], [$ask($boss, 'POST', "/sent/$row/again"), $json('stop'), $ask($boss, 'POST', '/sent/999999999/again')]);

    // Letters of other extensions
    $foreign = new class extends Notification
    {
        public function via(): array
        {
            return ['mail'];
        }

        public function toMail(): MailMessage
        {
            return (new MailMessage)->subject('Your order')->greeting('Hi')->line('It is **paid** & done.')->action('See it', 'https://panel.example.test/shop?a=1&b=2')->line('Thanks');
        }
    };
    $now(fn () => $mira->notifyNow(clone $foreign));
    $usual = $take()[0] ?? [];
    $is('the look', [200, 0], [$ask($boss, 'GET', '/look'), $json('look.version')]);
    $look = ['colour' => '#336699', 'logo' => null, 'logo_wide' => 100, 'name' => true, 'align' => 'center', 'all' => true, 'footer' => ['en' => [['v' => 'From '], ['k' => 'panel_name', 'f' => '']], 'ar' => $t('مرحبا')]];
    $is('save the look', [200, 1], [$ask($boss, 'PUT', '/look', ['look' => $look, 'version' => 0]), $json('look.version')]);
    $is('the look, two at once', 409, $ask($chief, 'PUT', '/look', ['look' => $look, 'version' => 0]));
    $is('a wrong colour', [422, 'colour'], [$ask($boss, 'PUT', '/look', ['look' => ['colour' => 'red'], 'version' => 1]), $json('stop')]);
    $now(fn () => $mira->notifyNow(clone $foreign));
    $dressed = $take()[0] ?? [];
    $is('dressed, with its own words and link', [true, true, true, 'Your order'], [str_contains($dressed['html'], '#336699'), str_contains($dressed['html'], 'https://panel.example.test/shop?a=1&amp;b=2'), str_contains($dressed['plain'], 'Thanks'), $dressed['subject']]);
    $is('before, it was as the panel makes it', false, str_contains($usual['html'], '#336699'));
    Mail::raw('Only words', fn ($message) => $message->to('mxt-mira@example.test')->subject('Raw'));
    $got = $take();
    $is('a letter built otherwise is left alone', ['Raw', 'Only words'], [$got[0]['subject'], trim($got[0]['plain'])]);

    // Pictures
    $image = imagecreatetruecolor(300, 120);
    imagefilledrectangle($image, 0, 0, 200, 60, 0xCC8844);
    imagejpeg($image, '/tmp/mxt-a.jpg');
    // Something behind the picture, and in its notes, must not survive.
    file_put_contents('/tmp/mxt-a.jpg', (string) file_get_contents('/tmp/mxt-a.jpg').'<?php echo "hidden";');
    $file = fn (string $path): UploadedFile => new UploadedFile($path, 'a.jpg', null, null, true);
    $is('a picture', [201, 300, 120], [$ask($boss, 'POST', '/pictures', files: ['picture' => $file('/tmp/mxt-a.jpg')]), $json('width'), $json('height')]);
    $picture = $json('id');
    $is('drawn anew', [200, false], [$ask($boss, 'GET', "/pictures/$picture"), str_contains((string) $last->getContent(), 'hidden')]);
    $is('no script runs from there', true, str_contains((string) $last->headers->get('Content-Security-Policy'), 'sandbox') && $last->headers->get('X-Content-Type-Options') === 'nosniff');
    file_put_contents('/tmp/mxt-b.jpg', '<svg onload=alert(1)>');
    $is('the browser asks again whether it is still this one', [true, true], [str_contains((string) $last->headers->get('Cache-Control'), 'no-cache'), (string) $last->headers->get('ETag') === '"'.DB::table('mailx_pictures')->where('id', $picture)->value('hash').'"']);
    $is('markup as a picture', [422, 'picture_kind', 404], [$ask($boss, 'POST', '/pictures', files: ['picture' => $file('/tmp/mxt-b.jpg')]), $json('stop'), $ask($boss, 'GET', '/pictures/99999999')]);
    $is('no picture at all', 422, $ask($boss, 'POST', '/pictures'));

    // A test to oneself, and to nobody else
    $doc = [...$letter('A test', 'Look'), 'blocks' => [['type' => 'picture', 'picture' => $picture, 'alt' => 'Hills', 'wide' => 60], ['type' => 'text', 'text' => $t('Look')]]];
    $is('a test', [200, 'mxt-boss@example.test'], [$ask($boss, 'POST', '/test', ['kind' => 'many', 'language' => 'en', 'doc' => $doc, 'to' => 'mxt-mira@example.test', 'email' => 'x@example.test']), $json('to')]);
    $got = $take();
    $is('one letter, to the writer', [1, 'mxt-boss@example.test', 1], [count($got), $got[0]['to'] ?? null, count($got[0]['pictures'] ?? [])]);
    $is('the picture travels along', true, str_contains($got[0]['html'], 'cid:'.$got[0]['pictures'][0]));
    $mode('login');
    config(['mail.mailers.mailxtest.username' => 'a', 'mail.mailers.mailxtest.password' => 'b']);
    Mail::purge('mailxtest');
    $is('a test the server does not let in', [409, 'reason.login'], [$ask($boss, 'POST', '/test', ['kind' => 'many', 'doc' => $doc]), $json('stop')]);
    $is('no address of the sign-in is told', false, str_contains((string) $json('about.detail'), 'somebody@'));
    $post($host);
    $post('nowhere.invalid');
    $is('no such mail server', [409, 'reason.no_host'], [$ask($boss, 'POST', '/test', ['kind' => 'many', 'doc' => $doc]), $json('stop')]);
    $post($host, 2599);
    $is('nobody listens there', [409, 'reason.away'], [$ask($boss, 'POST', '/test', ['kind' => 'many', 'doc' => $doc]), $json('stop')]);
    $post($host);
    $mode('hang');
    $from = microtime(true);
    $is('a mail server that says nothing', [409, 'reason.silent', true], [$ask($boss, 'POST', '/test', ['kind' => 'many', 'doc' => $doc]), $json('stop'), microtime(true) - $from < 20]);
    $mode('tls');
    $is('a mail server that cannot do what it says', [409, 'reason.tls'], [$ask($boss, 'POST', '/test', ['kind' => 'many', 'doc' => $doc]), $json('stop')]);
    $mode('ok');
    $take();
    foreach (range(1, 11) as $n) {
        $app->forgetScopedInstances();
        $request = Request::create('/api/admin/extensions/mail/test', 'POST', server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: json_encode(['kind' => 'many', 'doc' => $letter('x')]));
        $app->instance('request', $request);
        $app['auth']->forgetGuards();
        $app['auth']->guard('web')->setUser($sam2 ??= $chief->fresh());
        $codes[] = $kernel->handle($request)->getStatusCode();
    }
    $is('ten tests a minute', [200, 429], [$codes[9] ?? null, $codes[10] ?? null]);
    $take();

    // The check
    $is('the check', 200, $ask($boss, 'POST', '/check'));
    $words = array_column($json('found'), 'word', 'part');
    $is('it answers', ['way_good', 'sender_good'], [$words['way'] ?? null, $words['sender'] ?? null]);
    $mode('away');
    $ask($boss, 'POST', '/check');
    $is('it says so when nobody is there', 'reason.away', array_column($json('found'), 'word', 'part')['way'] ?? null);
    $mode('ok');
    $is('no letter for a check', [], $take());

    // Who gets a letter to many
    $count = function (array $who) use ($ask, $boss, $json): array {
        $ask($boss, 'POST', '/audience', ['who' => $who, 'q' => 'mxt-']);
        $names = array_column($json('people'), 'name');
        sort($names);

        return $names;
    };
    $everybody = ['mxt-boss', 'mxt-chief', 'mxt-lea', 'mxt-mira', 'mxt-omar', 'mxt-sam'];
    $is('all', $everybody, $count(['kind' => 'all']));
    $is('administrators', ['mxt-boss', 'mxt-chief'], $count(['kind' => 'admins']));
    $is('owners', ['mxt-mira', 'mxt-omar'], $count(['kind' => 'owners']));
    $is('owners on a node', ['mxt-mira', 'mxt-omar'], $count(['kind' => 'node', 'ids' => [$base->node_id]]));
    $is('owners on another node', [], $count(['kind' => 'node', 'ids' => [999999]]));
    $is('owners by egg', ['mxt-mira', 'mxt-omar'], $count(['kind' => 'egg', 'ids' => [$base->egg_id]]));
    $is('owners at a location', ['mxt-mira', 'mxt-omar'], $count(['kind' => 'location', 'ids' => [$base->node->location_id]]));
    Subuser::query()->forceCreate(['user_id' => $sam->id, 'server_id' => $calm->id, 'permissions' => ['control.console']]);
    $is('without a server, and helpers have one', ['mxt-boss', 'mxt-chief', 'mxt-lea'], $count(['kind' => 'none']));
    $is('some people', ['mxt-lea', 'mxt-omar'], $count(['kind' => 'people', 'ids' => [$lea->id, $omar->id]]));

    // Switching off: in the account, and with the link in a letter
    $mine = '/api/client/extensions/mail';
    $is('the switch', [401, 200, false], [$call(null, 'GET', $mine), $call($lea, 'GET', $mine), $json('off')]);
    $is('switched off', [200, true, true], [$call($lea, 'PUT', $mine, ['off' => true]), $json('off'), Off::is($lea)]);
    $is('and on', [200, false, false], [$call($lea, 'PUT', $mine, ['off' => false]), $json('off'), Off::is($lea)]);
    $link = parse_url(Off::link($lea), PHP_URL_PATH);
    $is('opening the link changes nothing', [200, false], [$call(null, 'GET', $link), Off::is($lea)]);
    $is('in the language of the person', true, str_contains((string) $last->getContent(), 'lang="fr"'));
    $is('pressing it does', [200, true], [$call(null, 'POST', $link), Off::is($lea)]);
    $is('and back', [200, false], [$call(null, 'POST', $link, ['to' => 'on']), Off::is($lea)]);
    $is('as mail programs press it', [200, true], [$call(null, 'POST', $link, ['List-Unsubscribe' => 'One-Click']), Off::is($lea)]);
    $is('a link of somebody else', [404, false], [$call(null, 'POST', str_replace($lea->uuid, $sam->uuid, $link)), Off::is($sam)]);
    $is('left out, and said', [5, 1], (function () use ($ask, $boss, $json, $everybody): array {
        $ask($boss, 'POST', '/audience', ['who' => ['kind' => 'people', 'ids' => User::query()->whereIn('username', $everybody)->pluck('id')->all()]]);

        return [$json('count'), $json('off')];
    })());

    // A letter to many, from the draft to the last person
    $who = ['kind' => 'people', 'ids' => [$mira->id, $omar->id, $lea->id, $sam->id]];
    $is('a draft', 201, $ask($boss, 'POST', '/sendings', ['letters' => [], 'who' => $who]));
    $id = $json('id');
    $ask($boss, 'GET', "/sendings/$id");
    $version = $json('version');
    $is('nothing in it yet', [422, 'nothing_written'], [$ask($boss, 'POST', "/sendings/$id/send", ['version' => $version, 'count' => 3]), $json('stop')]);
    $news = [...$letter('News'), 'blocks' => [['type' => 'text', 'text' => [['v' => 'Hello '], ['k' => 'person_name', 'f' => 'you'], ['v' => ', about '], ['k' => 'server_name', 'f' => 'no server']]], ['type' => 'button', 'text' => $t('Open'), 'to' => 'server']]];
    $is('written', [200, $version + 1], [$ask($boss, 'PUT', "/sendings/$id", ['letters' => ['en' => $news, 'ar' => $letter('أخبار', 'مرحبا')], 'who' => $who, 'version' => $version]), $json('version')]);
    $is('two at the same draft', [409, 'changed'], [$ask($chief, 'PUT', "/sendings/$id", ['letters' => ['en' => $news], 'who' => $who, 'version' => $version]), $json('stop')]);
    $version++;
    $is('a wrong number', [409, 'count', 3], [$ask($boss, 'POST', "/sendings/$id/send", ['version' => $version, 'count' => 400]), $json('stop'), $json('about.count')]);
    $is('without a number', 409, $ask($boss, 'POST', "/sendings/$id/send", ['version' => $version]));
    $is('a time long past', [422, 'when'], [$ask($boss, 'POST', "/sendings/$id/send", ['version' => $version, 'count' => 3, 'at' => 1000]), $json('stop')]);
    $is('nothing went out', [0, 'draft'], [count($take()), Sendings::find($id)->state]);
    $is('off it goes', [200, 'going', 3], [$ask($boss, 'POST', "/sendings/$id/send", ['version' => $version, 'count' => 3, 'at' => null]), $json('state'), $json('total')]);
    $is('pressed twice', 409, $ask($boss, 'POST', "/sendings/$id/send", ['version' => $version, 'count' => 3]));
    $is('a running one is not a draft', [409, 409], [$ask($boss, 'PUT', "/sendings/$id", ['letters' => [], 'who' => $who, 'version' => $version + 1]), $ask($boss, 'DELETE', "/sendings/$id")]);
    Step::one();
    $is('pause', [200, 'paused'], [$ask($boss, 'POST', "/sendings/$id/pause"), $json('state')]);
    $work();
    $is('nothing goes while it is paused', 1, count($first = $take()));
    $is('not back to the draft any more', 409, $ask($boss, 'POST', "/sendings/$id/back"));
    $is('on', [200, 'going'], [$ask($chief, 'POST', "/sendings/$id/go"), $json('state')]);
    $work();
    $work();
    $got = [...$first, ...$take()];
    $to = array_column($got, 'to');
    sort($to);
    $is('each of them once, without the one who does not want it', ['mxt-mira@example.test', 'mxt-omar@example.test', 'mxt-sam@example.test'], $to);
    $is('done', ['done', 3], [Sendings::find($id)->state, Sendings::counts(Sendings::find($id))['sent'] ?? 0]);
    $by = array_column($got, null, 'to');
    $is('Arabic for the one who reads it', 'أخبار', $by['mxt-omar@example.test']['subject']);
    $is('one server: its name and its page', [true, true], [str_contains($by['mxt-mira@example.test']['html'], '&lt;script&gt;'), str_contains($by['mxt-mira@example.test']['html'], "/server/$evil->uuidShort\"")]);
    $is('no server: the other words, and no button to nowhere', [true, false], [str_contains($by['mxt-sam@example.test']['plain'], 'Hello Sam Test, about no server'), str_contains($by['mxt-sam@example.test']['html'], '/server/')]);
    $head = array_column($by['mxt-sam@example.test']['head'], 1, 0);
    $is('mail programs can switch it off', ['<'.Off::link($sam).'>', 'List-Unsubscribe=One-Click'], [$head['List-Unsubscribe'] ?? null, $head['List-Unsubscribe-Post'] ?? null]);
    $is('and it says so in the letter', true, str_contains($by['mxt-sam@example.test']['plain'], Off::link($sam)));
    $is('nobody sees the others', [false, false], [isset($head['Cc']), str_contains($head['To'] ?? ',', ',')]);
    $is('who has it', [200, 3], [$ask($boss, 'GET', "/sendings/$id/people"), count($json('people'))]);
    $is('nothing to do again', 409, $ask($boss, 'POST', "/sendings/$id/again"));

    /** A letter to these people, already on its way. */
    $start = function (array $ids, ?User $by = null, ?int $at = null) use ($letter, $boss): int {
        $by ??= $boss;
        $id = Sendings::draft($by, ['en' => $letter('Round')], ['kind' => 'people', 'ids' => $ids]);
        Sendings::send($id, (int) Sendings::find($id)->version, count(array_diff($ids, DB::table('mailx_off')->pluck('user_id')->all())), $at, $by);

        return $id;
    };
    $states = fn (int $id): array => DB::table('mailx_to')->where('sending_id', $id)->join('users', 'users.id', '=', 'user_id')->orderBy('username')->get(['username', 'state', 'reason'])->map(fn (object $one): string => trim("$one->username $one->state $one->reason"))->all();

    // One address is wrong, one mailbox full: the others get theirs
    $mode('gone mxt-mira;full mxt-omar;ok');
    $id = $start([$mira->id, $omar->id, $sam->id]);
    $work();
    $is('some fail', ['mxt-mira failed address', 'mxt-omar waiting full', 'mxt-sam sent'], $states($id));
    $mode('ok');
    DB::table('mailx_to')->where('sending_id', $id)->update(['again_at' => 0]);
    DB::table('mailx_sendings')->where('id', $id)->update(['hold_until' => 0]);
    $work();
    $is('the full one later by itself', ['mxt-mira failed address', 'mxt-omar sent', 'mxt-sam sent'], $states($id));
    $is('again to whom it failed', [200, 1], [$ask($boss, 'POST', "/sendings/$id/again"), $json('count')]);
    $work();
    $is('all have it, once each', [['mxt-mira sent', 'mxt-omar sent', 'mxt-sam sent'], 3], [$states($id), count($take())]);
    $is('again to one who has it', 409, $ask($boss, 'POST', "/sendings/$id/again", ['person' => $sam->id]));

    // The mail server goes away in the middle: nobody is lost, nobody gets it twice, and it says why
    $id = $start([$mira->id, $omar->id, $sam->id]);
    Step::one();
    $mode('away');
    $work();
    $one = Sendings::find($id);
    $is('it waits', ['going', 'away', true, 2], [$one->state, $one->trouble, $one->hold_until > time(), DB::table('mailx_to')->where('sending_id', $id)->where('state', 'waiting')->count()]);
    $is('and waits', false, Step::one());
    $mode('ok');
    DB::table('mailx_sendings')->where('id', $id)->update(['hold_until' => 0]);
    $work();
    $is('it goes on', ['done', null, 3], [Sendings::find($id)->state, Sendings::find($id)->trouble, count($take())]);

    // Taken, and no answer: said as unsure, and not sent again by itself
    $mode('lost');
    $id = $start([$sam->id]);
    $work();
    $work();
    $is('unsure', [['mxt-sam unsure no_answer'], 1], [$states($id), count($take())]);
    $mode('ok');
    // The machine goes down while one is on its way
    $id = $start([$sam->id, $omar->id]);
    DB::table('mailx_to')->where('sending_id', $id)->where('user_id', $sam->id)->update(['state' => 'going', 'at' => time() - 1000]);
    Clock::minute();
    $work();
    $is('broken off', [['mxt-omar sent', 'mxt-sam unsure broken_off'], 1], [$states($id), count($take())]);

    // Between the press and the letter: somebody switches off, somebody is gone, somebody is no administrator any more
    $gone = $person('gone');
    $id = $start([$sam->id, $omar->id, $gone->id]);
    Off::set($omar, true);
    $gone->delete();
    $work();
    $is('asked again for each', [['mxt-omar left off', 'mxt-sam sent'], 1, 1], [$states($id), count($take()), DB::table('mailx_to')->where('sending_id', $id)->where('reason', 'gone')->count()]);
    Off::set($omar, false);
    $id = Sendings::draft($boss, ['en' => $letter('Admins')], ['kind' => 'admins']);
    $all = Mailx\Audience::willing(['kind' => 'admins', 'ids' => []])->count();
    Sendings::send($id, (int) Sendings::find($id)->version, $all, time() + 100, $boss);
    DB::table('users')->where('id', $chief->id)->update(['root_admin' => false]);
    DB::table('mailx_to')->where('sending_id', $id)->whereNotIn('user_id', [$boss->id, $chief->id])->delete();
    Clock::minute();
    $is('not before its time', ['planned', 0], [Sendings::find($id)->state, count($take())]);
    DB::table('mailx_sendings')->where('id', $id)->update(['plan_at' => time() - 1]);
    $is('something waits', true, Clock::waits());
    Clock::minute();
    $work();
    $is('at its time, and only to those who still are', [['mxt-boss sent', 'mxt-chief left other'], 1], [$states($id), count($take())]);
    DB::table('users')->where('id', $chief->id)->update(['root_admin' => true]);

    // The right of the writer is asked when it goes out
    $id = $start([$sam->id], $chief, time() + 100);
    DB::table('users')->where('id', $chief->id)->update(['root_admin' => false]);
    DB::table('mailx_sendings')->where('id', $id)->update(['plan_at' => time() - 1]);
    Clock::minute();
    $work();
    $is('the writer may not any more', ['paused', 'author', 0], [Sendings::find($id)->state, Sendings::find($id)->trouble, count($take())]);
    DB::table('users')->where('id', $chief->id)->update(['root_admin' => true]);
    $is('somebody who may takes it over', 200, $ask($boss, 'POST', "/sendings/$id/go"));
    $work();
    $is('and it goes', 1, count($take()));
    $is('back to the draft', [200, 'draft', 200], (function () use ($start, $sam, $ask, $boss, $json): array {
        $id = $start([$sam->id], null, time() + 100);

        return [$ask($boss, 'POST', "/sendings/$id/back"), $json('state'), $ask($boss, 'DELETE', "/sendings/$id")];
    })());
    $id = $start([$sam->id], null, time() + 100);
    DB::table('mailx_sendings')->where('id', $id)->update(['plan_at' => time() - 90_000]);
    Clock::minute();
    $is('far too late', ['paused', 'late', 0], [Sendings::find($id)->state, Sendings::find($id)->trouble, count($take())]);
    $is('stop', [200, 'stopped', ['mxt-sam left stopped']], [$ask($boss, 'POST', "/sendings/$id/stop"), $json('state'), $states($id)]);
    $is('stopped is stopped', [409, 409, 409], [$ask($boss, 'POST', "/sendings/$id/go"), $ask($boss, 'POST', "/sendings/$id/pause"), $ask($boss, 'POST', "/sendings/$id/again")]);
    $is('a new one from it', [201, 200, 404], [$ask($boss, 'POST', "/sendings/$id/copy"), $ask($boss, 'DELETE', "/sendings/$id"), $ask($boss, 'GET', "/sendings/$id")]);
    $is('the list of letters to people', 200, $ask($boss, 'GET', '/sendings'));

    // Never more than the limits, whatever is waiting
    DB::table('mailx_to')->update(['at' => null]);
    $id = $start([$mira->id, $omar->id, $sam->id]);
    DB::table('mailx_to')->where('sending_id', $id)->limit(1)->update(['at' => time()]);
    $room = Settings::minute() - 1;
    $is('room for the rest of the minute', $room, Step::room());
    $fill = array_map(fn (int $n): array => ['sending_id' => 0, 'user_id' => 900_000 + $n, 'state' => 'sent', 'at' => time() - 100], range(1, Settings::hour()));
    foreach (array_chunk($fill, 500) as $rows) {
        DB::table('mailx_to')->insert($rows);
    }
    $is('the hour is used up', 0, Step::room());
    (new Step)->handle();
    $is('so nothing goes, and a password does', [0, 1], [count($take()), (function () use ($now, $letters, $take): int {
        $now($letters['password']);

        return count($take());
    })()]);
    DB::table('mailx_to')->where('sending_id', 0)->delete();

    // Letters the panel does not have
    foreach (['backup' => 'backup_failed', 'suspend' => 'suspended', 'unsuspend' => 'unsuspended', 'transfer' => 'transferred'] as $operation => $kind) {
        $happens = fn () => $now(fn () => event(new OperationCompleted($calm->uuid, $operation, $kind !== 'backup_failed', $kind === 'backup_failed' ? '99999999-0000-4000-8000-000000000001' : $calm->uuid)));
        Cache::forget("mailx:told:$calm->uuid");
        $happens();
        $is("$kind is off at first", 0, count($take()));
        $ask($boss, 'GET', "/letters/$kind/en/start");
        $ask($boss, 'PUT', "/letters/$kind/en", ['doc' => $json('doc'), 'version' => 0]);
        $ask($boss, 'POST', "/letters/$kind/switch", ['on' => true]);
        if ($kind === 'backup_failed') {
            DB::table('backups')->insert(['server_id' => $calm->id, 'uuid' => '99999999-0000-4000-8000-000000000001', 'name' => 'Nightly', 'ignored_files' => '[]', 'disk' => 'wings', 'bytes' => 0, 'is_successful' => false, 'is_locked' => false, 'upload_id' => null, 'created_at' => now(), 'updated_at' => now(), 'completed_at' => now()]);
        }
        $happens();
        $got = $take();
        $is("$kind goes to the owner", [1, 'mxt-omar@example.test', true], [count($got), $got[0]['to'] ?? null, str_contains($got[0]['html'] ?? '', "/server/$calm->uuidShort".($kind === 'backup_failed' ? '/backups' : '').'"')]);
        if ($kind === 'backup_failed') {
            $is('it names the backup', true, str_contains($got[0]['plain'], 'Nightly'));
            $happens();
            $is('one an hour is enough', 0, count($take()));
        }
    }

    // Who may write
    $is('not oneself', [422, 'not_yourself'], [$ask($boss, 'PUT', '/writers', ['ids' => [$chief->id]]), $json('stop')]);
    $is('writers', [200, 1, 403], [$ask($boss, 'PUT', '/writers', ['ids' => [$boss->id, $mira->id]]), count($json('writers')), $ask($chief, 'GET', '')]);
    $is('all again', [200, 200], [$ask($boss, 'PUT', '/writers', ['ids' => []]), $ask($chief, 'GET', '')]);

    // Afterwards
    foreach (['letter', 'on', 'off', 'drop', 'look', 'writers', 'send', 'pause', 'go', 'stop', 'back', 'again', 'resend', 'delete'] as $what) {
        $is("in the log of the panel: $what", true, $logged($what));
    }
    DB::table('mailx_sent')->update(['at' => time() - 400 * 86_400]);
    DB::table('mailx_sendings')->whereIn('state', ['done', 'stopped'])->update(['ended_at' => time() - 400 * 86_400]);
    $done = DB::table('mailx_sendings')->where('state', 'done')->value('id');
    $numbers = Sendings::counts(Sendings::find((int) $done));
    Clock::tidy();
    $is('after the days: no names, the numbers stay', [0, 0, $numbers], [DB::table('mailx_sent')->count(), DB::table('mailx_to')->where('sending_id', $done)->count(), Sendings::counts(Sendings::find((int) $done))]);
    $lea->delete();
    $is('nothing stays of a deleted person', 0, DB::table('mailx_off')->where('user_id', $lea->id)->count());
} catch (Throwable $problem) {
    $wrong++;
    echo $problem, "\n";
}
$clean();
echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
