<?php

declare(strict_types=1);

namespace Mailx;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

/**
 * Why a letter did not go out: a word every language has a sentence for, whom it concerns, and the answer of the mail server without
 * anything secret in it. The talk with the server holds the password and the letter itself: it is looked at here and never kept.
 */
final readonly class Reason
{
    /** @param 'one'|'all'|'later'|'unsure' $whom one: this address; all: nobody would get one now; later: this address, but worth another try; unsure: the letter may have arrived */
    private function __construct(public string $word, public string $whom, public ?string $detail = null) {}

    public static function of(Throwable $problem): self
    {
        if (! $problem instanceof TransportExceptionInterface) {
            return new self('letter', 'one', self::safe($problem->getMessage()));
        }
        $talk = $problem->getDebug();
        $said = self::safe($problem->getMessage());
        // The last thing we said decides whom the answer was about.
        preg_match_all('/^\[[^\]]*\] > (EHLO|HELO|STARTTLS|AUTH|MAIL FROM|RCPT TO|DATA|\.$|RSET|NOOP)/mi', $talk, $all);
        $last = strtoupper((string) end($all[1]));
        $code = $problem instanceof UnexpectedResponseException || $problem->getCode() >= 400 ? $problem->getCode() : 0;
        if ($code === 0) {
            $message = strtolower($problem->getMessage());

            return match (true) {
                // The whole letter was handed over and the answer never came.
                $last === '.' => new self('no_answer', 'unsure'),
                str_contains($message, 'getaddrinfo') => new self('no_host', 'all'),
                preg_match('/crypto|certificate|starttls|tls required|ssl operation|ssl:.*handshake/', $message) === 1 => new self('tls', 'all', $said),
                str_contains($message, 'timed out') => new self('silent', 'all'),
                // An answer that is empty: the line to the mail server was cut.
                preg_match('/could not be established|closed|bytes on the wire|but got empty/', $message) === 1 => new self('away', 'all'),
                str_contains($message, 'authenticat') => new self('login', 'all', $said),
                default => new self('server', 'all', $said),
            };
        }

        return match (true) {
            in_array($code, [530, 534, 535, 538], true) || $last === 'AUTH' => new self('login', 'all', $said),
            $code === 421 => new self('busy', 'all', $said),
            $last === 'MAIL FROM' => new self('sender', 'all', $said),
            $last === 'RCPT TO' => match (true) {
                in_array($code, [452, 552], true) => new self('full', $code < 500 ? 'later' : 'one', $said),
                $code < 500 => new self('later', 'later', $said),
                default => new self('address', 'one', $said),
            },
            in_array($last, ['DATA', '.'], true) => $code < 500 ? new self('later', 'later', $said) : new self('refused', 'one', $said),
            default => new self('server', 'all', $said),
        };
    }

    /** Without addresses of pages, long signs that could be a key, and anything in quotes after "username". */
    public static function safe(string $message): string
    {
        $message = Doc::line($message, 1000);
        $message = (string) preg_replace('/^Expected response code "[^"]*" but got (?:code "\d+"|empty code)(?:, with message )?/', '', $message);
        $message = (string) preg_replace(['~\b[a-z][a-z0-9+.-]*://\S+~i', '/\b(user(?:name)?|password|token)\b\s*[:=]?\s*"[^"]*"/i', '~[A-Za-z0-9+/_=-]{32,}~'], ['[...]', '$1', '[...]'], $message);

        return trim(mb_substr(trim($message, ' ".'), 0, 280));
    }
}
