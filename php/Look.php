<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Services\Extensions\ExtensionRepository;

/** The look of all letters: colour, logo, head and footer, once for all. Without anything chosen it takes the colours of Roost, if that is there. */
final class Look
{
    private const string BLUE = '#2f6fb3';

    /** What Roost has at the start, for whoever never changed a colour there. */
    private const array ROOST = [
        'light' => ['page' => ['lightBackground', '#e5e6f3'], 'paper' => ['lightSurface', '#f9f9fe'], 'text' => ['lightText', '#24243a'], 'quiet' => ['lightQuiet', '#575872'], 'line' => ['lightLine', '#bec0d5'], 'main' => ['lightPrimary', '#eea158'], 'mark' => ['lightMark', '#8c4f02']],
        'dark' => ['page' => ['darkBackground', '#1c1c2f'], 'paper' => ['darkSurface', '#292940'], 'text' => ['darkText', '#ebecf7'], 'quiet' => ['darkQuiet', '#adafc8'], 'line' => ['darkLine', '#4a4b68'], 'main' => ['darkPrimary', '#f1a967'], 'mark' => ['darkMark', '#f2ad70']],
    ];

    private const array PLAIN = [
        'light' => ['page' => '#f1f1ef', 'paper' => '#ffffff', 'text' => '#1f2022', 'quiet' => '#5b5e63', 'line' => '#dcdcd8'],
        'dark' => ['page' => '#17181a', 'paper' => '#222427', 'text' => '#ececec', 'quiet' => '#abafb5', 'line' => '#3b3e43'],
    ];

    /** @return array{colour: string|null, logo: int|null, logo_wide: int, name: bool, align: string, footer: array<string, list<array<string, mixed>>>, all: bool, version: int} */
    public static function kept(): array
    {
        $row = DB::table('mailx_kept')->where('name', 'look')->first();
        $look = $row === null ? [] : (json_decode((string) $row->value, true) ?: []);

        return ['colour' => null, 'logo' => null, 'logo_wide' => 160, 'name' => true, 'align' => 'start', 'footer' => [], 'all' => false, ...$look, 'version' => (int) ($row->version ?? 0)];
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string, mixed>
     */
    public static function clean(array $raw): array
    {
        $colour = is_string($raw['colour'] ?? null) ? strtolower($raw['colour']) : null;
        throw_if($colour !== null && preg_match('/^#[0-9a-f]{6}$/D', $colour) !== 1, new Refused('colour', 422));
        $logo = is_int($raw['logo'] ?? null) ? $raw['logo'] : null;
        throw_if($logo !== null && ! DB::table('mailx_pictures')->where('id', $logo)->exists(), new Refused('picture_gone', 422));
        $footer = [];
        foreach (Catalog::LANGUAGES as $language) {
            $text = Doc::text($raw['footer'][$language] ?? [], ['values' => ['panel_name', 'panel_address', 'person_username', 'person_email']], 0, true, 1000, false);
            if (Doc::words($text) !== '') {
                $footer[$language] = $text;
            }
        }

        return ['colour' => $colour, 'logo' => $logo, 'logo_wide' => max(40, min(320, (int) ($raw['logo_wide'] ?? 160))), 'name' => (bool) ($raw['name'] ?? true),
            'align' => ($raw['align'] ?? '') === 'center' ? 'center' : 'start', 'footer' => $footer, 'all' => (bool) ($raw['all'] ?? false)];
    }

    public static function roost(): bool
    {
        return (bool) rescue(fn (): bool => app(ExtensionRepository::class)->isAvailable('roost'), false, false);
    }

    /**
     * @param  array<string, mixed>  $look
     * @return array{light: array<string, string>, dark: array<string, string>}
     */
    public static function palette(array $look): array
    {
        $out = [];
        $roost = $look['colour'] === null && self::roost();
        $settings = $roost ? app(ExtensionRepository::class)->settings('roost') : null;
        foreach (['light', 'dark'] as $scheme) {
            if ($settings !== null) {
                foreach (self::ROOST[$scheme] as $part => [$key, $usual]) {
                    $value = rescue(fn (): mixed => $settings->get("theme.$key"), null, false);
                    $out[$scheme][$part] = is_string($value) && preg_match('/^#[0-9a-f]{6}/i', $value) === 1 ? strtolower(substr($value, 0, 7)) : $usual;
                }
            } else {
                $main = $look['colour'] ?? self::BLUE;
                $out[$scheme] = [...self::PLAIN[$scheme], 'main' => $main, 'mark' => $main];
            }
            $on = $out[$scheme]['paper'];
            foreach (['text' => 7, 'quiet' => 4.5, 'mark' => 4.5] as $part => $need) {
                $out[$scheme][$part] = self::readable($out[$scheme][$part], $on, $need);
            }
            // The words on a button: black or white, whichever is read better.
            $out[$scheme]['on'] = self::contrast('#161616', $out[$scheme]['main']) >= self::contrast('#ffffff', $out[$scheme]['main']) ? '#161616' : '#ffffff';
        }

        return $out;
    }

    /** Moves a colour towards black or white until it can be read on its ground. */
    public static function readable(string $colour, string $on, float $need): string
    {
        $to = self::light($on) > 0.18 ? 0 : 255;
        for ($step = 0; $step < 20 && self::contrast($colour, $on) < $need; $step++) {
            $colour = '#'.implode('', array_map(fn (string $one): string => str_pad(dechex((int) round(hexdec($one) + ($to - hexdec($one)) * 0.12)), 2, '0', STR_PAD_LEFT), str_split(substr($colour, 1), 2)));
        }

        return self::contrast($colour, $on) < $need ? ($to === 0 ? '#000000' : '#ffffff') : $colour;
    }

    public static function contrast(string $a, string $b): float
    {
        [$x, $y] = [self::light($a), self::light($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    private static function light(string $hex): float
    {
        [$r, $g, $b] = array_map(function (string $one): float {
            $value = hexdec($one) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 1), 2));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
