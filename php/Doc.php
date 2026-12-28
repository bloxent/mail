<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Support\Facades\DB;

/**
 * A letter as it is kept: a subject, the line after it, and blocks. Text is a list of pieces, each either words or a value of the panel
 * ("k") with the words that stand there when it is not known ("f"). Nothing in it is ever run, and no HTML gets in.
 */
final class Doc
{
    public const int BLOCKS = 40;

    private const int WORDS = 20_000;

    private const array ALIGNS = ['start', 'center'];

    /**
     * What came from a page, made into a letter that can be kept. Whatever does not belong there is refused with a word that says why.
     *
     * @param  array<mixed>  $raw
     * @return array{subject: list<array<string, mixed>>, pre: list<array<string, mixed>>, blocks: list<array<string, mixed>>}
     */
    public static function clean(array $raw, string $kind, bool $strict = true): array
    {
        $of = Catalog::of($kind);
        $letter = ['subject' => self::text($raw['subject'] ?? [], $of, 0, $strict, 200, true), 'pre' => self::text($raw['pre'] ?? [], $of, 0, $strict, 200, true), 'blocks' => []];
        throw_if($strict && self::words($letter['subject']) === '', new Refused('subject', 422));
        $blocks = array_values(array_filter((array) ($raw['blocks'] ?? []), is_array(...)));
        throw_if(count($blocks) > self::BLOCKS, new Refused('long', 422));
        $words = 0;
        foreach ($blocks as $n => $block) {
            $made = self::block($block, $of, $n + 1, $strict);
            if ($made !== null) {
                $letter['blocks'][] = $made;
                $words += mb_strlen(json_encode($made, JSON_UNESCAPED_UNICODE) ?: '');
            }
        }
        throw_if($words > self::WORDS * 2, new Refused('long', 422));
        if ($strict) {
            throw_unless(array_filter($letter['blocks'], fn (array $one): bool => ! in_array($one['type'], ['line', 'footer'], true)), new Refused('empty', 422));
            $leads = array_column(array_filter($letter['blocks'], fn (array $one): bool => $one['type'] === 'button'), 'to');
            // Without this button nobody could set a new password.
            throw_if($of['must'] !== null && ! in_array($of['must'], $leads, true), new Refused("must_{$of['must']}", 422));
            Pictures::fit(self::pictures($letter));
        }

        return $letter;
    }

    /**
     * @param  array<mixed>  $block
     * @param  array{values: list<string>, links: list<string>}  $of
     * @return array<string, mixed>|null
     */
    private static function block(array $block, array $of, int $n, bool $strict): ?array
    {
        $align = in_array($block['align'] ?? null, self::ALIGNS, true) ? $block['align'] : 'start';
        $empty = fn (array $text): bool => self::words($text) === '';
        switch ($block['type'] ?? null) {
            case 'heading':
            case 'text':
            case 'footer':
                $text = self::text($block['text'] ?? [], $of, $n, $strict, 5000, $block['type'] === 'heading');

                // An empty line of the editor is nothing to keep, unless it is a footer: that one says "no words here".
                return $strict && $empty($text) && $block['type'] !== 'footer' ? null : ['type' => $block['type'], 'text' => $text, 'align' => $align];
            case 'line':
                return ['type' => 'line'];
            case 'facts':
                $rows = array_values(array_unique(array_filter((array) ($block['rows'] ?? []), fn (mixed $one): bool => in_array($one, $of['values'], true))));
                throw_if($strict && $rows === [], new Refused('facts', 422, ['block' => $n]));

                return ['type' => 'facts', 'rows' => $rows];
            case 'button':
                $label = self::text($block['text'] ?? [], $of, $n, $strict, 80, true, true);
                throw_if($strict && $empty($label), new Refused('button_words', 422, ['block' => $n]));
                $to = is_string($block['to'] ?? null) ? $block['to'] : '';
                if ($to !== 'url' && ! in_array($to, $of['links'], true)) {
                    throw_if($strict, new Refused('button_to', 422, ['block' => $n]));
                    $to = 'url';
                }
                $made = ['type' => 'button', 'text' => $label, 'to' => $to, 'align' => $align];
                if ($to === 'url') {
                    $made['url'] = self::address($block['url'] ?? '');
                    throw_if($strict && $made['url'] === null, new Refused('button_to', 422, ['block' => $n]));
                }

                return $made;
            case 'picture':
                $id = is_int($block['picture'] ?? null) ? $block['picture'] : 0;
                if (! DB::table('mailx_pictures')->where('id', $id)->exists()) {
                    throw_if($strict, new Refused('picture_gone', 422, ['block' => $n]));

                    return null;
                }
                $made = ['type' => 'picture', 'picture' => $id, 'alt' => self::line($block['alt'] ?? '', 200), 'wide' => max(10, min(100, (int) ($block['wide'] ?? 100))), 'align' => $align];
                $url = trim(is_string($block['url'] ?? null) ? $block['url'] : '');
                if ($url !== '') {
                    $made['url'] = self::address($url);
                    throw_if($strict && $made['url'] === null, new Refused('button_to', 422, ['block' => $n]));
                }

                return $made;
            default:
                throw_if($strict, new Refused('block', 422, ['block' => $n]));

                return null;
        }
    }

    /**
     * @param  array{values: list<string>}  $of
     * @return list<array<string, mixed>>
     */
    public static function text(mixed $raw, array $of, int $n, bool $strict, int $max, bool $single, bool $plain = false): array
    {
        $out = [];
        $long = 0;
        foreach (array_slice(is_array($raw) ? $raw : [], 0, 400) as $piece) {
            if (! is_array($piece)) {
                continue;
            }
            $made = array_filter(['b' => ! $plain && ! empty($piece['b']), 'i' => ! $plain && ! empty($piece['i'])]);
            if (isset($piece['k'])) {
                if (! in_array($piece['k'], $of['values'], true)) {
                    throw_if($strict, new Refused('value', 422, ['block' => $n]));

                    continue;
                }
                $out[] = ['k' => $piece['k'], 'f' => self::line($piece['f'] ?? '', 120)] + $made;
                $long += 20;

                continue;
            }
            $words = self::plain(is_string($piece['v'] ?? null) ? $piece['v'] : '', ! $single);
            if ($words === '') {
                continue;
            }
            if (! $plain && ! $single && isset($piece['a'])) {
                $url = self::address($piece['a']);
                throw_if($strict && $url === null, new Refused('link', 422, ['block' => $n]));
                $made += $url === null ? [] : ['a' => $url];
            }
            $long += mb_strlen($words);
            $last = array_key_last($out);
            // Pieces that look the same belong together.
            if ($last !== null && isset($out[$last]['v']) && array_diff_key($out[$last], ['v' => 0]) === $made) {
                $out[$last]['v'] .= $words;
            } else {
                $out[] = ['v' => $words] + $made;
            }
        }
        throw_if($long > $max, new Refused($n === 0 ? 'subject_long' : 'long', 422, ['block' => $n]));

        return $out;
    }

    /** Only real addresses of the web and of mail: nothing that runs, nothing that is read in two ways. */
    public static function address(mixed $url): ?string
    {
        $url = is_string($url) ? trim($url) : '';
        if ($url === '' || strlen($url) > 1000 || preg_match('/[\s\x00-\x1f\x7f<>"\\\\^`{|}]/u', $url) !== 0) {
            return null;
        }
        if (preg_match('/^mailto:[^\s@?]+@[^\s@?]+$/Di', $url) === 1) {
            return $url;
        }
        $parts = parse_url($url);

        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && ($parts['host'] ?? '') !== '' && ! isset($parts['user']) ? $url : null;
    }

    /** Words without signs that nobody sees: they could turn a sentence round or end a line of the head of a letter. */
    public static function plain(string $words, bool $lines = false): string
    {
        if (! mb_check_encoding($words, 'UTF-8')) {
            return '';
        }
        $words = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $words);
        $words = (string) preg_replace('/[\x00-\x08\x0b-\x1f\x7f\x{80}-\x{9f}\x{200b}\x{202a}-\x{202e}\x{2066}-\x{2069}\x{feff}]/u', '', $words);

        return $lines ? str_replace("\t", ' ', $words) : (string) preg_replace('/[\n\t]+/', ' ', $words);
    }

    public static function line(mixed $words, int $max): string
    {
        return mb_substr(trim(self::plain(is_string($words) ? $words : '')), 0, $max);
    }

    /** @param list<array<string, mixed>> $text */
    public static function words(array $text): string
    {
        return trim(implode('', array_map(fn (array $one): string => (string) ($one['v'] ?? ($one['f'] ?: '?')), $text)));
    }

    /**
     * @param  array{blocks: list<array<string, mixed>>}  $letter
     * @return list<int>
     */
    public static function pictures(array $letter): array
    {
        return array_values(array_unique(array_column(array_filter($letter['blocks'], fn (array $one): bool => $one['type'] === 'picture'), 'picture')));
    }

    /**
     * The words a letter begins with, from resources/lang/<language>/start.php: "Hello {person_name}" with values in braces.
     *
     * @return array{subject: list<array<string, mixed>>, pre: list<array<string, mixed>>, blocks: list<array<string, mixed>>}
     */
    public static function start(string $kind, string $language): array
    {
        $words = Say::part($language, "start.$kind");
        $falls = Say::part($language, 'start.unknown');
        $text = function (string $key) use ($words, $falls): array {
            $out = [];
            foreach (preg_split('/(\{[a-z_]+\})/', (string) ($words[$key] ?? ''), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
                $value = trim($piece, '{}');
                $out[] = $piece === $value ? ['v' => $piece] : ['k' => $value, 'f' => (string) ($falls[$value] ?? '')];
            }

            return $out;
        };
        $of = Catalog::of($kind);
        $blocks = [['type' => 'heading', 'text' => $text('heading'), 'align' => 'start'], ['type' => 'text', 'text' => $text('text'), 'align' => 'start']];
        $facts = ['added' => ['server_name', 'server_address', 'server_game'], 'installed' => ['server_name', 'server_address', 'server_game'], 'account' => ['person_username', 'person_email'],
            'backup_failed' => ['server_name', 'backup_name', 'backup_time', 'server_backup'], 'transferred' => ['server_name', 'server_address', 'server_node']][$kind] ?? [];
        if ($facts !== []) {
            $blocks[] = ['type' => 'facts', 'rows' => $facts];
        }
        if (($words['button'] ?? '') !== '') {
            $blocks[] = ['type' => 'button', 'text' => $text('button'), 'to' => $of['links'][0], 'align' => 'start'];
        }
        if (($words['after'] ?? '') !== '') {
            $blocks[] = ['type' => 'text', 'text' => $text('after'), 'align' => 'start'];
        }

        return ['subject' => $text('subject'), 'pre' => $text('pre'), 'blocks' => $blocks];
    }
}
