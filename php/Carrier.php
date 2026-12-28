<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;
use Pterodactyl\Models\User;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Throwable;

/** Sends one finished letter of ours through the mail settings of the panel. */
final class Carrier
{
    /**
     * @param  array<string, mixed>  $about  what the list of sent letters says about it
     * @param  string|null  $off  the link that switches letters to many off
     *
     * @throws Throwable what the mail server answered
     */
    public static function carry(User $to, Painted $letter, array $about, ?string $off = null, int $wait = 15): void
    {
        $row = Journal::begin(['user_id' => $to->id, 'address' => $to->email, 'own' => true, ...$about]);
        try {
            self::quickly($wait, function () use ($to, $letter, $off): void {
                Mail::mailer()->send(['html' => new HtmlString(' '), 'raw' => ' '], [Post::OURS => true], function (Message $message) use ($to, $letter, $off): void {
                    // Only the address: a name somebody chose has no place in the head of a letter.
                    $message->to($to->email);
                    $email = $message->getSymfonyMessage();
                    $letter->into($email);
                    $head = $email->getHeaders();
                    $head->addTextHeader('Auto-Submitted', 'auto-generated');
                    if ($off !== null) {
                        $head->addTextHeader('List-Unsubscribe', "<$off>");
                        $head->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
                    }
                });
            });
        } catch (Throwable $problem) {
            Journal::failed($row, Reason::of($problem));
            throw $problem;
        }
        Journal::sent($row);
    }

    /** A mail server that does not answer must hold up neither a page nor the queue, where the letters for new passwords wait as well. */
    public static function quickly(int $seconds, callable $do): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $stream = $transport instanceof SmtpTransport ? $transport->getStream() : null;
        $usual = $stream instanceof SocketStream ? $stream->getTimeout() : null;
        $stream instanceof SocketStream && $stream->setTimeout((float) $seconds);
        try {
            $do();
        } catch (Throwable $problem) {
            // The next letter begins with a new connection, not with what is left of this one.
            $transport instanceof EsmtpTransport && rescue(fn () => $transport->stop(), report: false);
            throw $problem;
        } finally {
            $stream instanceof SocketStream && $usual !== null && $stream->setTimeout($usual);
        }
    }
}
