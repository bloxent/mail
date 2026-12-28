<?php

// What can be proven without sending: words, values, colours, reasons, the letter as a mail program gets it. Run by tests/run.sh inside a panel.
declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Mailx\Audience;
use Mailx\Catalog;
use Mailx\Check;
use Mailx\Doc;
use Mailx\Frame;
use Mailx\Look;
use Mailx\Off;
use Mailx\Paint;
use Mailx\Pictures;
use Mailx\Reason;
use Mailx\Refused;
use Mailx\Say;
use Mailx\Values;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

ini_set('memory_limit', '512M');
require '/app/vendor/autoload.php';
require __DIR__.'/own.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
    }
};
$stop = function (callable $do): ?string {
    try {
        $do();

        return null;
    } catch (Refused $no) {
        return $no->getMessage();
    }
};
$own = getenv('MAILX') ?: null;
$is('the code of this folder', true, $own === null || str_starts_with((string) (new ReflectionClass(Doc::class))->getFileName(), $own));
$is('the provider asks for our name', true, str_contains((string) file_get_contents(dirname((string) (new ReflectionClass(Mailx\Named::class))->getFileName()).'/Named.php'), 'orStop'));

$user = new User(['username' => 'mira', 'name_first' => 'Mira', 'name_last' => 'Lang', 'email' => 'mira@example.test', 'language' => 'de']);
$user->id = 7;
$user->uuid = '11111111-2222-4333-8444-555555555555';
$server = function (string $name, string $alias = 'play.example.test'): Server {
    $one = new Server;
    $one->forceFill(['id' => 0, 'name' => $name, 'uuid' => 'aaaaaaaa-2222-4333-8444-555555555555', 'uuidShort' => 'aaaaaaaa']);
    $one->setRelation('allocation', (new Allocation)->forceFill(['ip' => '10.0.0.1', 'ip_alias' => $alias, 'port' => 25565]));
    $one->setRelation('node', null);
    $one->setRelation('egg', (new Egg)->forceFill(['name' => null]));

    return $one;
};
$look = [...Look::clean([]), 'colour' => '#b45f2a'];
$text = fn (string $words): array => [['v' => $words]];
$doc = fn (array $blocks, mixed $subject = null): array => ['subject' => $subject ?? $text('Hello'), 'pre' => [], 'blocks' => $blocks];

// Every letter we bring, in every language: whole, with everything it needs, and no raw names in it.
foreach (array_keys(Catalog::all()) as $kind) {
    foreach (Catalog::LANGUAGES as $language) {
        if ($kind === 'many') {
            continue;
        }
        $start = Doc::start($kind, $language);
        $is("$kind $language is whole", null, $stop(fn () => Doc::clean($start, $kind)));
        $values = Values::of($user, in_array('server_name', Catalog::of($kind)['values'], true) ? [$server('Nightfall')] : [], $language, [], ['reset' => 'https://panel.example.test/r', 'setup' => 'https://panel.example.test/s']);
        $made = Paint::letter(Doc::clean($start, $kind), $values, $look);
        $is("$kind $language has no raw names", 0, preg_match('/\{[a-z_]+\}|ext-mail::|person_name|server_name/', $made->subject.$made->html.$made->plain));
        $is("$kind $language direction", $language === 'ar' ? 'rtl' : 'ltr', preg_match('/<html[^>]* dir="(\w+)"/', $made->html, $dir) ? $dir[1] : null);
        $unknown = Paint::letter(Doc::clean($start, $kind), Values::of(null, [], $language, [], ['reset' => 'https://panel.example.test/r', 'setup' => 'https://panel.example.test/s']), $look);
        $is("$kind $language with nothing known", 0, preg_match('/\{[a-z_]+\}|ext-mail::|person_name|server_name/', $unknown->subject.$unknown->html.$unknown->plain));
    }
}
foreach (Catalog::LANGUAGES as $language) {
    $falls = Say::part($language, 'start.unknown');
    foreach (Catalog::all() as $kind => $of) {
        $is("$language has words for unknown values of $kind", [], array_values(array_filter($of['values'], fn (string $one): bool => ($falls[$one] ?? '') === '')));
    }
}

// What a letter may not hold
$is('no subject', 'subject', $stop(fn () => Doc::clean($doc([['type' => 'text', 'text' => $text('x')]], $text('  ')), 'many')));
$is('nothing in it', 'empty', $stop(fn () => Doc::clean($doc([['type' => 'line']]), 'many')));
$is('no way to a new password', 'must_reset', $stop(fn () => Doc::clean($doc([['type' => 'text', 'text' => $text('x')]]), 'password')));
$is('no way into the account', 'must_setup', $stop(fn () => Doc::clean($doc([['type' => 'button', 'text' => $text('x'), 'to' => 'panel']]), 'account')));
$is('a value that letter does not know', 'value', $stop(fn () => Doc::clean($doc([['type' => 'text', 'text' => [['k' => 'server_name', 'f' => '']]]]), 'password')));
$is('a button nowhere', 'button_to', $stop(fn () => Doc::clean($doc([['type' => 'button', 'text' => $text('x'), 'to' => 'url', 'url' => 'javascript:alert(1)']]), 'many')));
$is('a button without words', 'button_words', $stop(fn () => Doc::clean($doc([['type' => 'button', 'text' => [], 'to' => 'panel']]), 'many')));
$is('a kind of block nobody knows', 'block', $stop(fn () => Doc::clean($doc([['type' => 'html', 'html' => '<script>']]), 'many')));
$is('facts without any', 'facts', $stop(fn () => Doc::clean($doc([['type' => 'facts', 'rows' => ['nothing']]]), 'many')));
$is('a link that runs', 'link', $stop(fn () => Doc::clean($doc([['type' => 'text', 'text' => [['v' => 'x', 'a' => 'javascript:alert(1)']]]]), 'many')));
$is('a picture that is not there', 'picture_gone', $stop(fn () => Doc::clean($doc([['type' => 'picture', 'picture' => 999999999]]), 'many')));
$is('too many blocks', 'long', $stop(fn () => Doc::clean($doc(array_fill(0, 200, ['type' => 'line'])), 'many')));
$is('too many words', true, in_array($stop(fn () => Doc::clean($doc(array_fill(0, 38, ['type' => 'text', 'text' => $text(str_repeat('x', 20000))])), 'many')), ['long', null], true));
$is('nonsense is a letter with nothing in it', ['subject' => [], 'pre' => [], 'blocks' => []], Doc::clean(['subject' => 5, 'pre' => 'x', 'blocks' => 'no'], 'many', false));

foreach (['https://example.test/a?b=1&c=2' => true, 'http://example.test' => true, 'mailto:help@example.test' => true, 'javascript:alert(1)' => false, 'data:text/html,x' => false, "https://a.test/\r\nBcc: x@example.test" => false, '//example.test' => false, 'https://user:word@example.test/' => null, 'ftp://example.test' => false, ' ' => false] as $url => $fine) {
    $fine === null || $is("address $url", $fine, Doc::address($url) !== null);
}

// Names somebody chose are words, never markup, never a line of the head, never a link.
$evil = '<script>alert(1)</script>"><img src=x onerror=1> '."\r\nBcc: x@example.test\n".'{person_name} {{ config("app.key") }} @php';
$letter = Doc::clean($doc([['type' => 'heading', 'text' => [['k' => 'server_name', 'f' => 'x']]], ['type' => 'text', 'text' => [['v' => '<b>no</b> & {server_name}'], ['k' => 'server_name', 'f' => 'x', 'b' => true]]], ['type' => 'facts', 'rows' => ['server_name', 'server_address', 'server_end']],
    ['type' => 'button', 'text' => [['k' => 'server_name', 'f' => 'x']], 'to' => 'server']], [['v' => 'About '], ['k' => 'server_name', 'f' => 'x']]), 'many');
$made = Paint::letter($letter, Values::of($user, [$server($evil, '<i>alias</i>')], 'en'), $look);
$is('no script', false, str_contains($made->html, '<script'));
$is('no picture from a name', 0, preg_match('/<img[^>]+src=x/', $made->html));
$is('typed markup stays words', true, str_contains($made->html, '&lt;b&gt;no&lt;/b&gt; &amp; {server_name}'));
$is('one line in the subject', 0, preg_match('/[\r\n]/', $made->subject));
$is('nothing is worked out', true, str_contains($made->html, '{{ config(') && str_contains($made->plain, '{{ config('));
$is('an unknown fact is left out', false, str_contains($made->html, Say::in('en', 'values.server_end')));
$is('the button leads to this server', true, str_contains($made->html, 'href="'.Values::site().'/server/aaaaaaaa"') && str_contains($made->plain, Values::site().'/server/aaaaaaaa'));
$is('a name like an address is no link', false, str_contains(Values::name('www.example.test'), 'www.example.test'));
$is('an ordinary name stays', 'Nightfall 2.0', Values::name('Nightfall 2.0'));
$is('ipv6', true, str_contains((string) Values::of($user, [$server('a', 'fe80::1')], 'en')->get('server_address'), '[fe80::1]:25565'));
$none = $server('a');
$none->setRelation('allocation', null);
$is('a server without an address, an egg without a name', [null, null], [Values::of($user, [$none], 'en')->get('server_address'), Values::of($user, [$none], 'en')->get('server_game')]);

// Unknown values: their other words, or nothing
$letter = Doc::clean($doc([['type' => 'text', 'text' => [['v' => 'Until '], ['k' => 'server_end', 'f' => 'never'], ['v' => ', last '], ['k' => 'server_backup', 'f' => '']]]]), 'many');
$is('words for the unknown', true, str_contains(Paint::letter($letter, Values::of($user, [$server('a')], 'en'), $look)->plain, 'Until never, last'));
// Several servers in one letter
$many = Values::of($user, array_map(fn (int $n): Server => $server("Server $n"), range(1, 10)), 'en', total: 23);
$is('several names', true, str_contains((string) $many->get('server_name'), 'Server 5') && str_contains((string) $many->get('server_name'), '18') && ! str_contains((string) $many->get('server_name'), 'Server 6'));
$is('with several, the button leads to the list', Values::site(), $many->link('server'));

// The letter as a mail program gets it
$made = Paint::letter(Doc::clean(Doc::start('installed', 'en'), 'installed'), Values::of($user, [$server('Nightfall')], 'en'), $look, ['off' => 'https://panel.example.test/off']);
$is('nothing from outside is loaded', 0, preg_match('/(src|background|srcset)\s*=\s*"?https?:|url\(\s*[\'"]?https?:|<link|<script|<iframe|<form/i', $made->html));
$is('the way to switch off is in both', true, str_contains($made->html, 'https://panel.example.test/off') && str_contains($made->plain, 'https://panel.example.test/off'));
$is('dark programs', true, str_contains($made->html, 'prefers-color-scheme'));
$is('the plain text has no markup', 0, preg_match('/<[a-z]/i', $made->plain));
$is('short enough for every mail program', true, strlen($made->html) < 100_000);

// Colours stay readable whatever somebody chooses
foreach (['#ffffff', '#000000', '#ffff00', '#b45f2a', '#7f7f7f', '#00ff88'] as $colour) {
    $all = Look::palette([...$look, 'colour' => $colour]);
    foreach (['light', 'dark'] as $scheme) {
        $c = $all[$scheme];
        $is("$colour $scheme", true, Look::contrast($c['on'], $c['main']) >= 4.5 && Look::contrast($c['text'], $c['paper']) >= 7 && Look::contrast($c['quiet'], $c['paper']) >= 4.5 && Look::contrast($c['mark'], $c['paper']) >= 4.5);
    }
}
$is('a colour that is none', 'colour', $stop(fn () => Look::clean(['colour' => 'red;}'])));

// Letters of other extensions: taken apart or left alone
$is('a letter built otherwise is left alone', null, Frame::letter(['something' => 1], 'x'));
$framed = Frame::letter(['level' => 'info', 'greeting' => 'Hi <b>', 'introLines' => ['One **two**'], 'actionText' => 'Go', 'actionUrl' => 'https://panel.example.test/x?a=1&b=2', 'outroLines' => ['End'], 'salutation' => null], 'Subject');
$is('a letter of the usual kind is dressed', true, $framed !== null);
$made = Paint::letter($framed, Values::of($user, [], 'en'), $look);
$is('with its words and its link', true, str_contains($made->html, 'a=1&amp;b=2') && str_contains($made->plain, 'https://panel.example.test/x?a=1&b=2') && str_contains($made->html, 'Hi &lt;b&gt;') && str_contains($made->plain, 'End'));

// Why a letter failed, from what mail servers really answer
$fails = function (string $message, int $code, string $talk): Reason {
    $one = $code ? new UnexpectedResponseException($message, $code) : new TransportException($message);
    $one->appendDebug($talk);

    return Reason::of($one);
};
$at = '[2026-12-28T10:00:00.000000+00:00]';
foreach ([
    ['no_host', 'all', 'Connection could not be established with host "nowhere:587": stream_socket_client(): php_network_getaddresses: getaddrinfo for nowhere failed', 0, ''],
    ['away', 'all', 'Connection could not be established with host "mail:587": stream_socket_client(): Unable to connect to mail:587 (Connection refused)', 0, ''],
    ['away', 'all', 'Expected response code "250" but got empty code.', 0, "$at > MAIL FROM:<a@example.test>\n"],
    ['no_answer', 'unsure', 'Expected response code "250" but got empty code.', 0, "$at > DATA\n$at > .\n"],
    ['silent', 'all', 'Connection to "mail:587" timed out.', 0, ''],
    ['tls', 'all', 'Unable to connect with STARTTLS: stream_socket_enable_crypto(): SSL operation failed', 0, "$at > STARTTLS\n"],
    ['login', 'all', 'Expected response code "250" but got code "535", with message "535 5.7.8 Username and Password not accepted"', 535, "$at > AUTH LOGIN\n"],
    ['sender', 'all', 'Expected response code "250" but got code "550", with message "550 not owned"', 550, "$at > MAIL FROM:<a@example.test>\n"],
    ['address', 'one', 'Expected response code "250/251/252" but got code "550", with message "550 No such user"', 550, "$at > MAIL FROM:<a@example.test>\n$at > RCPT TO:<b@example.test>\n"],
    ['full', 'later', 'Expected response code "250/251/252" but got code "452", with message "452 over quota"', 452, "$at > RCPT TO:<b@example.test>\n"],
    ['later', 'later', 'Expected response code "250" but got code "451", with message "451 Greylisted"', 451, "$at > DATA\n$at > .\n"],
    ['refused', 'one', 'Expected response code "250" but got code "554", with message "554 spam"', 554, "$at > DATA\n$at > .\n"],
    ['busy', 'all', 'Expected response code "220" but got code "421", with message "421 Too many"', 421, ''],
    ['no_answer', 'unsure', 'Connection to "mail:587" has been closed unexpectedly.', 0, "$at > DATA\n$at > .\n"],
    ['letter', 'one', 'x', -1, ''],
] as [$word, $whom, $message, $code, $talk]) {
    $why = $code === -1 ? Reason::of(new RuntimeException('no')) : $fails($message, $code, $talk);
    $is("reason $word", [$word, $whom], [$why->word, $why->whom]);
}
$is('no secrets in a reason', false, (bool) preg_match('/https?:|abcdefghijklmnopqrst|"root"/', Reason::safe('see https://x.test/a?token=abcdefghijklmnopqrstuvwxyz0123456789 username "root" abcdefghijklmnopqrstuvwxyz0123456789ABCD')));

// The DNS, with made-up answers
config(['mail.from.address' => 'a@example.test']);
$found = fn (array $dns): array => array_column(array_slice((new ReflectionClass(Check::class))->newInstance(fn (string $name): array => $dns[$name] ?? [])->all(), 3), 'word');
$is('nothing in the DNS', ['spf_none', 'dkim_unknown', 'dmarc_none'], $found([]));
$is('all in the DNS', ['spf_good', 'dkim_good', 'dmarc_good'], $found(['example.test' => ['x', 'v=spf1 mx -all'], 's1._domainkey.example.test' => ['v=DKIM1; p=MIGf'], '_dmarc.example.test' => ['v=DMARC1; p=none']]));
$is('two lines, a key taken back', ['spf_two', 'dkim_unknown', 'dmarc_none'], $found(['example.test' => ['v=spf1 mx -all', 'v=spf1 ~all'], 'default._domainkey.example.test' => ['v=DKIM1; p=']]));
$is('open to all', 'spf_open', $found(['example.test' => ['v=spf1 +all']])[0]);

// Pictures: only what was drawn anew
$file = function (string $bytes, string $name): UploadedFile {
    file_put_contents($path = tempnam('/tmp', 'mxt'), $bytes);

    return new UploadedFile($path, $name, null, null, true);
};
$is('markup is no picture', 'picture_kind', $stop(fn () => Pictures::take($file('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'a.png'))));
$is('php is no picture', 'picture_kind', $stop(fn () => Pictures::take($file('<?php echo 1;', 'a.jpg'))));
$is('no file', true, $stop(fn () => Pictures::take(null)) !== null);
$png = function (int $w, int $h): string {
    $image = imagecreatetruecolor($w, $h);
    imagefilledrectangle($image, 0, 0, $w, intdiv($h, 2), 0xB45F2A);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
};
$is('far too many pixels', 'picture_big', $stop(fn () => Pictures::take($file(substr_replace($png(10, 10), pack('N2', 30000, 30000), 16, 8), 'a.png'))));

// Who, from whatever comes in
$is('nobody knows this group', ['kind' => 'all', 'ids' => []], Audience::clean(['kind' => 'x; drop', 'ids' => [1]]));
$is('numbers only', ['kind' => 'node', 'ids' => [3, 4]], Audience::clean(['kind' => 'node', 'ids' => ['3', 'x', 4, -1, 4, []]]));
$is('nobody chosen is nobody', 0, Audience::query(['kind' => 'people', 'ids' => []])->count());
$sign = basename(Off::link($user));
$is('the link of one person', [true, false, false], [Off::fits($user->uuid, $sign), Off::fits('11111111-2222-4333-8444-555555555556', $sign), Off::fits($user->uuid, str_repeat('0', 40))]);
$is('language', ['de', 'zh', 'en', 'en'], array_map(Catalog::language(...), ['de_AT', 'zh-Hans', null, 'xx']));
$is('which written one', ['de', 'en', 'fr', null], [Catalog::choose(['en', 'de'], 'de'), Catalog::choose(['en', 'de'], 'fr'), Catalog::choose(['fr', 'ru'], 'es'), Catalog::choose([], 'en')]);

echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
