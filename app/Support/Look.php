<?php

namespace App\Support;

/** What a super admin can choose for the look of the product: ready main colours, and the letters of titles and of texts. */
class Look
{
    /** White words stand on the main colour, dark ones on the second. */
    public const THEMES = [
        ['name' => 'Chili', 'main' => '#C62A1B', 'accent' => '#F2B01E'], ['name' => 'Brick', 'main' => '#9C3A1A', 'accent' => '#F0B25A'],
        ['name' => 'Beetroot', 'main' => '#8E1F4B', 'accent' => '#F4B3A0'], ['name' => 'Turmeric brown', 'main' => '#7A4A0C', 'accent' => '#F2C230'],
        ['name' => 'Olive', 'main' => '#56611C', 'accent' => '#E9C94A'], ['name' => 'Aubergine', 'main' => '#4A2C6B', 'accent' => '#F2B01E'],
    ];

    /** Letters of titles, names of dishes, prices and buttons. */
    public const DEFAULT_HEADING = 'baloo';

    public const DEFAULT = 'google';

    /** @var array<string, mixed>|null */
    private static ?array $kept = null;

    /** The list the app is built with: ui/src/fonts.json. The files lie in public/fonts. @return array<string, array<string, mixed>> */
    public static function fonts(bool $forText = false): array
    {
        self::$kept ??= json_decode((string) file_get_contents(base_path('ui/src/fonts.json')), true);

        return $forText ? array_filter(self::$kept['fonts'], fn (array $font): bool => ! ($font['heading'] ?? false)) : self::$kept['fonts'];
    }

    /** @return array<string, string> key and name, for a list to choose from */
    public static function names(bool $forText): array
    {
        return array_map(fn (array $font): string => $font['name'], self::fonts($forText));
    }

    /** @return array<string, string> key and address, for the preview */
    public static function files(): array
    {
        return array_map(fn (array $font): string => url('fonts/'.$font['files'][0]['file']), self::fonts());
    }

    /** What a page loads for the chosen letters. @return array{body: string, heading: string, stack: string, heading_stack: string, faces: list<array<string, string>>} */
    public static function letters(?string $body, ?string $heading): array
    {
        $body = isset(self::fonts(true)[$body]) ? $body : self::DEFAULT;
        $heading = isset(self::fonts()[$heading]) ? $heading : self::DEFAULT_HEADING;
        $faces = [];
        foreach (array_unique([$body, $heading]) as $key) {
            foreach (self::fonts()[$key]['files'] as $file) {
                $faces[] = ['family' => self::fonts()[$key]['name'], 'weight' => $file['weight'], 'url' => url('fonts/'.$file['file']), 'range' => self::$kept['ranges'][$file['set']]];
            }
        }

        return ['body' => $body, 'heading' => $heading, 'stack' => "'".self::fonts()[$body]['name']."'", 'heading_stack' => "'".self::fonts()[$heading]['name']."'", 'faces' => $faces];
    }

    /** How well one colour is read on another, as WCAG counts it: from 1 to 21, and words need 4.5. */
    public static function contrast(string $a, string $b): float
    {
        $light = function (string $colour): float {
            $parts = array_map(function (string $part): float {
                $c = hexdec($part) / 255;

                return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            }, str_split(ltrim($colour, '#'), 2));

            return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2];
        };
        [$x, $y] = [$light($a), $light($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }
}
