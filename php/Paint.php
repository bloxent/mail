<?php

declare(strict_types=1);

namespace Mailx;

/**
 * Draws a letter: HTML that old mail programs understand too (tables, colours at each part), and the same words as plain text. Every
 * word and every value is escaped here, the only place where HTML is made.
 */
final class Paint
{
    /** @var array{light: array<string, string>, dark: array<string, string>} */
    private array $colours;

    /** @var array<int, array{id: string, mime: string, data: string}> */
    private array $inside = [];

    /** @param array<string, mixed> $look */
    private function __construct(private readonly array $look, private readonly Values $values, private readonly bool $inline, private readonly bool $rtl)
    {
        $this->colours = Look::palette($look);
    }

    /**
     * @param  array<string, mixed>  $letter
     * @param  array<string, mixed>  $look
     * @param  array{off?: string, scheme?: string, inline?: bool, rtl?: bool}  $more  off: the link that switches letters to many off;
     *                                                                                                  scheme: draw it as a mail program in the dark would; inline: pictures in the page and not beside it
     */
    public static function letter(array $letter, Values $values, array $look, array $more = []): Painted
    {
        $me = new self($look, $values, $more['inline'] ?? false, $more['rtl'] ?? $values->language === 'ar');

        return $me->draw($letter, $more);
    }

    /**
     * @param  array<string, mixed>  $letter
     * @param  array<string, mixed>  $more
     */
    private function draw(array $letter, array $more): Painted
    {
        $subject = mb_substr($this->said($letter['subject']), 0, 250);
        $rows = $lines = [];
        $footer = null;
        foreach ($letter['blocks'] as $block) {
            if ($block['type'] === 'footer') {
                $footer = $block;

                continue;
            }
            [$html, $plain] = $this->block($block);
            if ($html !== '') {
                $rows[] = $html;
                $lines[] = $plain;
            }
        }
        $foot = $footer['text'] ?? $this->look['footer'][$this->values->language] ?? $this->look['footer']['en'] ?? [['v' => Say::in($this->values->language, 'letter.footer', ['name' => $this->values->get('panel_name') ?? ''])]];
        $small = [];
        if (Doc::words($foot) !== '') {
            $small[] = $this->rich($foot, 'quiet');
            $lines[] = "--\n".$this->said($foot, true);
        }
        if (isset($more['off'])) {
            $words = fn (string $key): string => Say::in($this->values->language, "letter.$key");
            $small[] = self::e($words('off_why')).' <a class="quiet" href="'.self::e($more['off']).'" style="color:'.$this->colours['light']['quiet'].';text-decoration:underline">'.self::e($words('off')).'</a>';
            $lines[] = $words('off_why')."\n".$words('off').': '.$more['off'];
        }

        return new Painted($subject, $this->page($subject, $this->said($letter['pre']), $rows, $small, $more['scheme'] ?? null), trim(implode("\n\n", array_filter($lines, fn (string $one): bool => $one !== '')))."\n", array_values($this->inside));
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array{string, string}
     */
    private function block(array $block): array
    {
        $c = $this->colours['light'];
        $align = $this->side($block['align'] ?? 'start');
        switch ($block['type']) {
            case 'heading':
                return [$this->row('<h1 class="text" style="margin:0;font-size:24px;line-height:1.3;font-weight:700;color:'.$c['text'].'">'.$this->rich($block['text'], 'text').'</h1>', 'text', $align), $this->said($block['text'])];
            case 'text':
                return [$this->row($this->rich($block['text'], 'text'), 'text', $align), $this->said($block['text'], true)];
            case 'line':
                return ['<tr><td style="padding:10px 32px"><div class="line" style="border-top:1px solid '.$c['line'].';font-size:0;line-height:0">&nbsp;</div></td></tr>', '----------'];
            case 'facts':
                return $this->facts($block['rows']);
            case 'button':
                $url = $block['to'] === 'url' ? ($block['url'] ?? null) : $this->values->link($block['to']);
                // A button that would lead nowhere is not drawn. In an invitation it is missing when the person has a password already.
                if ($url === null) {
                    return ['', ''];
                }
                $label = $this->said($block['text']);
                $html = '<table role="presentation" cellpadding="0" cellspacing="0" border="0"'.($align === 'center' ? ' align="center"' : '').'><tr><td class="main" bgcolor="'.$c['main'].'" style="border-radius:8px;background:'.$c['main'].'">'
                    .'<a class="on" href="'.self::e($url).'" target="_blank" style="display:inline-block;padding:13px 24px;font-size:16px;line-height:1.25;font-weight:600;color:'.$c['on'].';text-decoration:none;border-radius:8px">'.self::e($label).'</a></td></tr></table>';
                if (in_array($block['to'], ['reset', 'setup'], true)) {
                    $html .= '<p class="quiet" style="margin:14px 0 0;font-size:13px;line-height:1.5;color:'.$c['quiet'].'">'.self::e(Say::in($this->values->language, 'letter.copy')).'<br><span dir="ltr" style="word-break:break-all">'.self::e($url).'</span></p>';
                }

                return [$this->row($html, 'text', $align), "$label:\n$url"];
            case 'picture':
                return $this->picture($block, $align);
            case 'html':
                // Made by Frame.php out of a letter of the panel, never out of what somebody wrote here.
                return [$this->row($block['html'], 'text'), $block['plain']];
            default:
                return ['', ''];
        }
    }

    /**
     * @param  list<string>  $rows
     * @return array{string, string}
     */
    private function facts(array $rows): array
    {
        $c = $this->colours['light'];
        $label = fn (string $key): string => Say::in($this->values->language, "values.$key");
        // Several servers: each with its own lines, so that an address stands beside the name it belongs to.
        $one = array_values(array_filter($rows, fn (string $key): bool => ! str_starts_with($key, 'server_')));
        $of = array_values(array_diff($rows, $one));
        $groups = [];
        if (count($this->values->servers) > 1 && $of !== []) {
            $groups[] = array_map(fn (string $key): array => [$key, $this->values->get($key)], $one);
            foreach ($this->values->servers as $server) {
                $groups[] = array_map(fn (string $key): array => [$key, $server[$key] ?? null], $of);
            }
        } else {
            $groups[] = array_map(fn (string $key): array => [$key, $this->values->get($key)], $rows);
        }
        $html = '';
        $plain = [];
        foreach ($groups as $group) {
            // What the panel does not know is not in the list, rather than an empty line.
            $known = array_values(array_filter($group, fn (array $row): bool => $row[1] !== null && $row[1] !== ''));
            foreach ($known as $n => [$key, $value]) {
                $edge = $html !== '' && $n === 0 ? "border-top:1px solid {$c['line']};padding-top:10px;" : '';
                $end = $n === count($known) - 1 ? 'padding-bottom:10px;' : '';
                $html .= '<tr><td class="quiet line" valign="top" style="'.$edge.$end.'padding-'.($this->rtl ? 'left' : 'right').':18px;font-size:14px;line-height:1.7;color:'.$c['quiet'].';white-space:nowrap">'.self::e($label($key)).'</td>'
                    .'<td class="text line" valign="top" width="100%" style="'.$edge.$end.'font-size:15px;line-height:1.6;color:'.$c['text'].';word-break:break-word"><bdi>'.self::e($value).'</bdi></td></tr>';
                $plain[] = $label($key).': '.$value;
            }
            $known === [] || $plain[] = '';
        }
        if ($html === '') {
            return ['', ''];
        }
        if ($this->values->more > 0 && $of !== []) {
            $more = Say::in($this->values->language, 'letter.servers_more', ['count' => $this->values->more]);
            $html .= '<tr><td class="quiet" colspan="2" style="font-size:14px;line-height:1.6;color:'.$c['quiet'].'">'.self::e($more).'</td></tr>';
            $plain[] = $more;
        }

        return [$this->row('<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">'.$html.'</table>', 'text'), trim(implode("\n", $plain))];
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array{string, string}
     */
    private function picture(array $block, string $align): array
    {
        $picture = Pictures::find($block['picture']);
        if ($picture === null) {
            return ['', ''];
        }
        $wide = (int) round(536 * $block['wide'] / 100);
        $image = $this->image($picture, min($wide, $picture->width), (string) $block['alt']);
        $url = $block['url'] ?? null;

        return [$this->row($url === null ? $image : '<a href="'.self::e($url).'" target="_blank" style="text-decoration:none">'.$image.'</a>', 'text', $align), trim(($block['alt'] === '' ? '' : "[{$block['alt']}]").($url === null ? '' : "\n$url"))];
    }

    private function image(object $picture, int $wide, string $alt): string
    {
        $id = "picture{$picture->id}@mail";
        if (! $this->inline) {
            $this->inside[(int) $picture->id] = ['id' => $id, 'mime' => $picture->mime, 'data' => (string) base64_decode((string) $picture->data)];
        }

        return '<img src="'.($this->inline ? "data:$picture->mime;base64,$picture->data" : "cid:$id").'" width="'.$wide.'" alt="'.self::e($alt).'" style="display:inline-block;width:'.$wide.'px;max-width:100%;height:auto;border:0;border-radius:6px;vertical-align:middle">';
    }

    private function row(string $html, string $class, string $align = ''): string
    {
        return '<tr><td class="in '.$class.'"'.($align === '' ? '' : ' align="'.$align.'"').' style="padding:10px 32px;font-size:16px;line-height:1.6;color:'.$this->colours['light']['text'].';text-align:'.($align ?: $this->side('start')).'">'.$html.'</td></tr>';
    }

    private function side(string $align): string
    {
        return $align === 'center' ? 'center' : ($this->rtl ? 'right' : 'left');
    }

    /** @param list<array<string, mixed>> $text */
    private function rich(array $text, string $class): string
    {
        $html = '';
        foreach ($text as $one) {
            $words = isset($one['k']) ? '<bdi>'.self::e($this->value($one)).'</bdi>' : str_replace("\n", '<br>', self::e($one['v']));
            $words = isset($one['b']) ? "<strong>$words</strong>" : $words;
            $words = isset($one['i']) ? "<em>$words</em>" : $words;
            $colour = $this->colours['light'][$class === 'quiet' ? 'quiet' : 'mark'];
            $html .= isset($one['a']) ? '<a class="'.($class === 'quiet' ? 'quiet' : 'mark').'" href="'.self::e($one['a']).'" target="_blank" style="color:'.$colour.';text-decoration:underline">'.$words.'</a>' : $words;
        }

        return $html;
    }

    /** @param list<array<string, mixed>> $text */
    private function said(array $text, bool $links = false): string
    {
        return trim(implode('', array_map(fn (array $one): string => isset($one['k']) ? $this->value($one) : $one['v'].($links && isset($one['a']) && trim($one['v']) !== $one['a'] ? " ({$one['a']})" : ''), $text)));
    }

    /** @param array<string, mixed> $one */
    private function value(array $one): string
    {
        return $this->values->get($one['k']) ?? (string) $one['f'];
    }

    /**
     * @param  list<string>  $rows
     * @param  list<string>  $small
     */
    private function page(string $subject, string $pre, array $rows, array $small, ?string $scheme): string
    {
        $c = $this->colours['light'];
        $d = $this->colours['dark'];
        $dark = fn (string $before = ''): string => "$before.page{background:{$d['page']}!important}$before.sheet{background:{$d['paper']}!important;border-color:{$d['line']}!important}$before.text{color:{$d['text']}!important}"
            ."$before.quiet{color:{$d['quiet']}!important}$before.mark{color:{$d['mark']}!important}$before.line{border-color:{$d['line']}!important}$before.main{background:{$d['main']}!important}$before.on{color:{$d['on']}!important}";
        $css = 'body{margin:0;padding:0;-webkit-text-size-adjust:100%}table{border-collapse:separate}@media(max-width:600px){.in{padding-left:20px!important;padding-right:20px!important}.around{padding:12px 8px!important}}'
            .($scheme === 'dark' ? $dark() : ($scheme === 'light' ? '' : '@media(prefers-color-scheme:dark){'.$dark().'}'.$dark('[data-ogsc] ')));
        $way = $this->rtl ? 'rtl' : 'ltr';
        $font = "font-family:-apple-system,'Segoe UI',Roboto,'Helvetica Neue',Arial,'Noto Sans','Noto Sans Arabic',sans-serif";
        $align = $this->side($this->look['align']);
        $logo = $this->look['logo'] === null ? null : Pictures::find((int) $this->look['logo']);
        $name = (string) $this->values->get('panel_name');
        $head = trim(($logo === null ? '' : $this->image($logo, min($this->look['logo_wide'], $logo->width), $name))
            .($this->look['name'] || $logo === null ? ($logo === null ? '' : ($this->look['align'] === 'center' ? '<br>' : '&nbsp;&nbsp; ')).'<span class="text" style="font-size:17px;font-weight:700;color:'.$c['text'].';vertical-align:middle">'.self::e($name).'</span>' : ''));
        $foot = implode('', array_map(fn (string $one): string => '<p class="quiet" style="margin:0 0 8px;font-size:13px;line-height:1.6;color:'.$c['quiet'].'">'.$one.'</p>', $small));

        return '<!DOCTYPE html><html lang="'.($this->values->language).'" dir="'.$way.'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark">'
            .'<title>'.self::e($subject).'</title><style>'.$css.'</style>'.($scheme === null ? '' : '<base target="_blank">').'</head>'
            .'<body class="page" dir="'.$way.'" style="margin:0;padding:0;background:'.$c['page'].'">'
            .($pre === '' ? '' : '<div style="display:none;max-height:0;overflow:hidden;opacity:0">'.self::e($pre).str_repeat('&#847;&zwnj;&nbsp;', 40).'</div>')
            .'<table role="presentation" class="page" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:'.$c['page'].';'.$font.'"><tr><td class="around" align="center" style="padding:28px 12px">'
            .'<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0"><tr><td><![endif]-->'
            .'<table role="presentation" class="sheet" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background:'.$c['paper'].';border:1px solid '.$c['line'].';border-radius:12px">'
            .'<tr><td class="in" align="'.$align.'" style="padding:26px 32px 12px;text-align:'.$align.'">'.$head.'</td></tr>'.implode('', $rows).'<tr><td style="font-size:0;line-height:0;height:20px">&nbsp;</td></tr></table>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px"><tr><td class="in" align="'.$align.'" style="padding:18px 32px;text-align:'.$align.'">'.$foot.'</td></tr></table>'
            .'<!--[if mso]></td></tr></table><![endif]--></td></tr></table></body></html>';
    }

    public static function e(?string $words): string
    {
        return htmlspecialchars((string) $words, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
