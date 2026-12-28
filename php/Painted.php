<?php

declare(strict_types=1);

namespace Mailx;

use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

/** A finished letter, before it is put into an envelope. */
final readonly class Painted
{
    /** @param list<array{id: string, mime: string, data: string}> $pictures */
    public function __construct(public string $subject, public string $html, public string $plain, public array $pictures) {}

    /** Takes the place of what the letter said before. Everything is ready by now, so this is all or nothing. */
    public function into(Email $email): void
    {
        $parts = array_map(fn (array $one): DataPart => new DataPart($one['data'], str_replace('@mail', '', $one['id']).($one['mime'] === 'image/png' ? '.png' : '.jpg'), $one['mime'])->asInline()->setContentId($one['id']), $this->pictures);
        if ($this->subject !== '') {
            $email->subject($this->subject);
        }
        $email->html($this->html)->text($this->plain);
        foreach ($parts as $part) {
            $email->addPart($part);
        }
    }
}
