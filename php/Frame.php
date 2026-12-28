<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;

/** The letter of somebody else, the panel's own or that of another extension, in our look. Its words stay as they are. */
final class Frame
{
    /**
     * @param  array<string, mixed>  $data  what the panel hands to its own template: greeting, introLines, actionText and so on
     * @return array<string, mixed>|null null where the letter is not made of lines, and is left alone
     */
    public static function letter(array $data, string $subject): ?array
    {
        $lines = fn (string $key): array => is_array($data[$key] ?? null) ? array_values($data[$key]) : [];
        if ($lines('introLines') === [] && $lines('outroLines') === []) {
            return null;
        }
        $blocks = [];
        if (is_string($data['greeting'] ?? null) && $data['greeting'] !== '') {
            $blocks[] = ['type' => 'heading', 'text' => [['v' => Doc::line($data['greeting'], 300)]]];
        }
        $blocks = [...$blocks, ...array_map(self::line(...), $lines('introLines'))];
        $url = $data['actionUrl'] ?? null;
        if (is_string($url) && $url !== '' && is_string($data['actionText'] ?? null)) {
            if (preg_match('~^(https?://|mailto:)~i', $url) !== 1) {
                return null;
            }
            $blocks[] = ['type' => 'button', 'text' => [['v' => Doc::line($data['actionText'], 200)]], 'to' => 'url', 'url' => $url];
        }
        $blocks = [...$blocks, ...array_map(self::line(...), $lines('outroLines'))];
        if (is_string($data['salutation'] ?? null) && $data['salutation'] !== '') {
            $blocks[] = ['type' => 'text', 'text' => [['v' => Doc::plain($data['salutation'], true)]]];
        }

        return ['subject' => [['v' => Doc::line($subject, 250)]], 'pre' => [], 'blocks' => $blocks];
    }

    /** @return array<string, mixed> */
    private static function line(mixed $line): array
    {
        $text = strip_tags($line instanceof Htmlable ? $line->toHtml() : (is_scalar($line) ? (string) $line : ''));
        // The panel reads its lines as Markdown. Only words with weight and safe links are taken over.
        $html = strip_tags((string) Str::inlineMarkdown($text, ['html_input' => 'strip', 'allow_unsafe_links' => false]), ['strong', 'em', 'a', 'code', 'br']);

        return ['type' => 'html', 'html' => trim($html), 'plain' => trim($text)];
    }
}
