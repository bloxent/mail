<?php

declare(strict_types=1);

namespace Mailx;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Throwable;

/** Looks whether letters can go out, without sending one and without changing anything. */
final class Check
{
    /** Names many mail services give their key. The right one is only known to whoever set it up. */
    private const array KEYS = ['default', 'mail', 'dkim', 'google', 'selector1', 'selector2', 'k1', 'k2', 's1', 's2', 'smtp', 'key1', 'zoho', 'brevo', 'mxvault', 'resend', 'pm', 'protonmail'];

    /** @var Closure(string): list<string> */
    private Closure $texts;

    /** @param (Closure(string): list<string>)|null $texts how the texts of a name are asked for */
    public function __construct(?Closure $texts = null)
    {
        $this->texts = $texts ?? static fn (string $name): array => array_values(array_filter(array_map(
            static fn (array $one): string => (string) ($one['txt'] ?? ''), @dns_get_record($name, DNS_TXT) ?: [])));
    }

    /** @return list<array{part: string, tone: string, word: string, about: array<string, string|int>, detail?: string|null}> */
    public function all(): array
    {
        $token = (string) Str::uuid();
        $alive = "mailx:alive:$token";
        rescue(fn () => Alive::dispatch($alive));
        $out = [$this->way(), $this->sender()];
        $domain = self::domain();
        if ($domain !== null) {
            $out = [...$out, $this->spf($domain), $this->dkim($domain), $this->dmarc($domain)];
        }
        $end = microtime(true) + 6;
        while (! ($runs = Cache::has($alive)) && microtime(true) < $end) {
            usleep(200_000);
        }
        array_splice($out, 1, 0, [self::says('queue', $runs ? 'good' : 'warn', $runs ? 'queue_good' : 'queue_silent')]);

        return $out;
    }

    /**
     * @param  array<string, string|int>  $about
     * @return array{part: string, tone: string, word: string, about: array<string, string|int>, detail: string|null}
     */
    private static function says(string $part, string $tone, string $word, array $about = [], ?string $detail = null): array
    {
        return ['part' => $part, 'tone' => $tone, 'word' => $word, 'about' => $about, 'detail' => $detail];
    }

    /** Whether the mail server answers and lets us in. It is greeted and left again: no letter. */
    private function way(): array
    {
        $kind = (string) config('mail.default');
        $transport = (string) config("mail.mailers.$kind.transport", $kind);
        if (in_array($transport, ['log', 'array'], true)) {
            return self::says('way', 'bad', 'way_nowhere');
        }
        if ($transport !== 'smtp') {
            return self::says('way', 'off', 'way_other', ['kind' => $transport]);
        }
        $about = ['host' => Doc::line((string) config("mail.mailers.$kind.host"), 191), 'port' => (int) config("mail.mailers.$kind.port")];
        try {
            Carrier::quickly(8, function (): void {
                $smtp = Mail::mailer()->getSymfonyTransport();
                if ($smtp instanceof SmtpTransport) {
                    $smtp->start();
                    $smtp->stop();
                }
            });
        } catch (Throwable $problem) {
            $why = Reason::of($problem);

            return self::says('way', 'bad', "reason.$why->word", $about, $why->detail);
        }

        return self::says('way', 'good', 'way_good', $about);
    }

    private function sender(): array
    {
        $from = Doc::line((string) config('mail.from.address'), 191);
        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            return self::says('sender', 'bad', 'sender_none');
        }

        // What the panel has when nobody ever set it.
        return $from === 'hello@example.com' ? self::says('sender', 'bad', 'sender_usual', ['address' => $from]) : self::says('sender', 'good', 'sender_good', ['address' => $from]);
    }

    private static function domain(): ?string
    {
        $from = (string) config('mail.from.address');
        $domain = strtolower(substr((string) strrchr($from, '@'), 1));
        $domain = $domain === '' ? '' : (string) (idn_to_ascii($domain) ?: '');

        return preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/D', $domain) === 1 ? $domain : null;
    }

    private function spf(string $domain): array
    {
        $all = array_values(array_filter(($this->texts)($domain), fn (string $one): bool => preg_match('/^v=spf1(\s|$)/i', $one) === 1));

        return match (true) {
            $all === [] => self::says('spf', 'warn', 'spf_none', ['domain' => $domain]),
            count($all) > 1 => self::says('spf', 'bad', 'spf_two', ['domain' => $domain]),
            preg_match('/\+all\b|\sall\b/i', $all[0]) === 1 => self::says('spf', 'warn', 'spf_open', ['domain' => $domain], self::cut($all[0])),
            default => self::says('spf', 'good', 'spf_good', ['domain' => $domain], self::cut($all[0])),
        };
    }

    private function dkim(string $domain): array
    {
        $end = microtime(true) + 6;
        foreach (self::KEYS as $key) {
            if (microtime(true) > $end) {
                break;
            }
            foreach (($this->texts)("$key._domainkey.$domain") as $one) {
                if (preg_match('/(^|;)\s*p=[A-Za-z0-9+\/]/', $one) === 1) {
                    return self::says('dkim', 'good', 'dkim_good', ['key' => $key]);
                }
            }
        }

        return self::says('dkim', 'off', 'dkim_unknown');
    }

    private function dmarc(string $domain): array
    {
        foreach (["_dmarc.$domain", '_dmarc.'.implode('.', array_slice(explode('.', $domain), -2))] as $name) {
            foreach (($this->texts)($name) as $one) {
                if (preg_match('/^v=DMARC1\s*(;|$)/i', $one) === 1) {
                    return self::says('dmarc', 'good', 'dmarc_good', [], self::cut($one));
                }
            }
        }

        return self::says('dmarc', 'warn', 'dmarc_none', ['domain' => $domain]);
    }

    private static function cut(string $text): string
    {
        return Doc::line($text, 280);
    }
}
