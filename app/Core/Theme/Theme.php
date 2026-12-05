<?php

declare(strict_types=1);

namespace App\Core\Theme;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The installation's colours. A handful of base colours per mode (paper,
 * text, accent and the status colours); app.css derives every other token
 * from them. Whoever hosts AIMS chooses a preset and may override any colour
 * from a JSON file. Values are validated as #RRGGBB before they reach the
 * page; the readable text colour on top of each one is computed here.
 */
final class Theme
{
    /** Base colours, in the order the page uses them. */
    public const KEYS = ['paper', 'text', 'accent', 'success', 'warning', 'danger', 'agent', 'info'];

    /** Colours that carry text or icons on top of them as a solid fill. */
    private const FILLS = ['accent', 'success', 'warning', 'danger', 'agent', 'info'];

    /** @var array<string, array{label: string, light: array<string,string>, dark: array<string,string>}> */
    public const PRESETS = [
        'terracota' => [
            'label' => 'Terracota',
            'light' => [
                'paper' => '#FBFAF9', 'text' => '#221E1B', 'accent' => '#C55026',
                'success' => '#15803D', 'warning' => '#A16207', 'danger' => '#CE2727',
                'agent' => '#6D28D9', 'info' => '#0369A1',
            ],
            'dark' => [
                'paper' => '#1B1A18', 'text' => '#E9E6E2', 'accent' => '#E67A4C',
                'success' => '#4ADE80', 'warning' => '#FBBF24', 'danger' => '#F87171',
                'agent' => '#A78BFA', 'info' => '#38BDF8',
            ],
        ],
        'tinta' => [
            'label' => 'Tinta',
            'light' => [
                'paper' => '#F4F5F2', 'text' => '#1C2333', 'accent' => '#1D2B64',
                'success' => '#2E7D4F', 'warning' => '#A15C07', 'danger' => '#B3261E',
                'agent' => '#0F766E', 'info' => '#1D4ED8',
            ],
            'dark' => [
                'paper' => '#14161C', 'text' => '#E6E8EE', 'accent' => '#8FA3E8',
                'success' => '#6CCB91', 'warning' => '#F2B35C', 'danger' => '#F08A82',
                'agent' => '#2DD4BF', 'info' => '#93B4FF',
            ],
        ],
        'bosque' => [
            'label' => 'Bosque',
            'light' => [
                'paper' => '#F3F5F0', 'text' => '#1E2A1F', 'accent' => '#2F6B3A',
                'success' => '#0E7C66', 'warning' => '#A16207', 'danger' => '#B42318',
                'agent' => '#7C3AED', 'info' => '#0E6BA8',
            ],
            'dark' => [
                'paper' => '#121612', 'text' => '#E3EAE0', 'accent' => '#7BC48A',
                'success' => '#5EEAD4', 'warning' => '#FACC15', 'danger' => '#FCA5A5',
                'agent' => '#C4B5FD', 'info' => '#7DD3FC',
            ],
        ],
        'grafito' => [
            'label' => 'Grafito',
            'light' => [
                'paper' => '#F7F7F6', 'text' => '#1A1A1A', 'accent' => '#2B2B2B',
                'success' => '#1F7A4D', 'warning' => '#9A6700', 'danger' => '#C0362C',
                'agent' => '#5B4BC4', 'info' => '#1F6FB2',
            ],
            'dark' => [
                'paper' => '#17181A', 'text' => '#EDEDED', 'accent' => '#E5E5E5',
                'success' => '#5BD39A', 'warning' => '#F5C04E', 'danger' => '#FF8A80',
                'agent' => '#B4A9FF', 'info' => '#8CC8FF',
            ],
        ],
    ];

    /** @return array{light: array<string,string>, dark: array<string,string>} */
    public static function colors(): array
    {
        $preset = (string) config('theme.preset', 'terracota');
        $file = config('theme.file');

        return Cache::rememberForever(
            'aims:theme:'.sha1($preset.'|'.$file.'|'.(is_string($file) && is_file($file) ? filemtime($file) : '')),
            fn () => self::resolve($preset, is_string($file) && $file !== '' ? $file : null),
        );
    }

    /** @return array{light: array<string,string>, dark: array<string,string>} */
    public static function resolve(string $preset, ?string $file): array
    {
        if (! isset(self::PRESETS[$preset])) {
            Log::warning('theme: unknown preset, using terracota', ['preset' => $preset]);
            $preset = 'terracota';
        }
        $base = self::PRESETS[$preset];
        $custom = [];
        if ($file !== null) {
            $raw = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (is_array($raw)) {
                $custom = $raw;
            } else {
                Log::warning('theme: AIMS_THEME_FILE is not readable JSON, ignoring it', ['file' => $file]);
            }
        }

        $out = [];
        foreach (['light', 'dark'] as $mode) {
            foreach (self::KEYS as $key) {
                $value = $custom[$mode][$key] ?? null;
                if (self::valid($value)) {
                    $out[$mode][$key] = strtoupper($value);
                } elseif ($mode === 'dark' && $value === null && in_array($key, self::FILLS, true)
                    && self::valid($custom['light'][$key] ?? null)) {
                    // A custom colour without its dark pair: a lighter version of it.
                    $out[$mode][$key] = self::mix($custom['light'][$key], '#FFFFFF', 0.4);
                } else {
                    $out[$mode][$key] = $base[$mode][$key];
                }
                if ($value !== null && ! self::valid($value)) {
                    Log::warning('theme: invalid colour, using the preset one', ['mode' => $mode, 'key' => $key]);
                }
            }
        }

        return $out;
    }

    /** The CSS custom properties for the <html> style attribute. */
    public static function style(): string
    {
        $c = self::colors();
        $vars = [];
        foreach (['light', 'dark'] as $mode) {
            foreach (self::KEYS as $key) {
                $vars[] = "--t-{$key}-{$mode}:{$c[$mode][$key]}";
            }
            foreach (self::FILLS as $key) {
                $vars[] = "--t-{$key}-fg-{$mode}:".self::readableOn($c[$mode][$key], $c[$mode]);
            }
        }

        return implode(';', $vars);
    }

    public static function mix(string $a, string $b, float $t): string
    {
        $pa = array_map('hexdec', str_split(ltrim($a, '#'), 2));
        $pb = array_map('hexdec', str_split(ltrim($b, '#'), 2));

        return '#'.implode('', array_map(fn ($x, $y) => sprintf('%02X', (int) round($x + ($y - $x) * $t)), $pa, $pb));
    }

    public static function valid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1;
    }

    /**
     * Text colour for a solid fill: whichever of white or the darkest of the
     * palette's paper/text reads better (WCAG contrast).
     *
     * @param  array<string,string>  $palette
     */
    public static function readableOn(string $fill, array $palette): string
    {
        $dark = self::luminance($palette['text']) < self::luminance($palette['paper']) ? $palette['text'] : $palette['paper'];
        $light = '#FFFFFF';

        return self::contrast($fill, $light) >= self::contrast($fill, $dark) ? $light : $dark;
    }

    public static function contrast(string $a, string $b): float
    {
        [$x, $y] = [self::luminance($a), self::luminance($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    public static function luminance(string $hex): float
    {
        $c = array_map(function (string $p): float {
            $v = hexdec($p) / 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }
}
