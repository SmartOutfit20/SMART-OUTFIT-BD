<?php

namespace App\Support;

/**
 * Derives the storefront palette (primary, secondary, gradients, footer) from
 * two base colours, mirroring the reference theme so every component shades
 * identically.
 */
class ThemeColors
{
    public static function fromColors(
        ?string $primary,
        ?string $secondary,
        ?string $footer,
        ?string $copyright
    ): array {
        $primary = self::normalizeHex($primary, '#1d1b1b');
        $secondary = self::normalizeHex($secondary, '#ff0000');
        $footer = self::normalizeHex($footer, '#2c2b2b');
        $copyright = self::normalizeHex($copyright, '#000000');

        $primaryDark = self::darken($primary, 18);
        $primaryLight = self::lighten($primary, 12);
        $primaryDarker = self::darken($primary, 38);
        $secondaryDark = self::darken($secondary, 18);
        $secondaryLight = self::lighten($secondary, 12);
        $secondaryDarker = self::darken($secondary, 38);

        return [
            'primary' => $primary,
            'primary_dark' => $primaryDark,
            'primary_light' => $primaryLight,
            'primary_darker' => $primaryDarker,
            'primary_rgb' => self::toRgbString($primary),
            'primary_soft' => self::mixWithWhite($primary, 94),
            'primary_softer' => self::mixWithWhite($primary, 90),
            'primary_muted' => self::mixWithWhite($primary, 85),
            'secondary' => $secondary,
            'secondary_dark' => $secondaryDark,
            'secondary_light' => $secondaryLight,
            'secondary_darker' => $secondaryDarker,
            'secondary_rgb' => self::toRgbString($secondary),
            'secondary_soft' => self::mixWithWhite($secondary, 94),
            'secondary_softer' => self::mixWithWhite($secondary, 88),
            'footer' => $footer,
            'copyright' => $copyright,
            'gradient_primary' => "linear-gradient(90deg, {$primaryDarker} 0%, {$primaryDark} 48%, {$primary} 100%)",
            'gradient_secondary' => "linear-gradient(90deg, {$secondaryDarker} 0%, {$secondaryDark} 48%, {$secondary} 100%)",
            'gradient_primary_135' => "linear-gradient(135deg, {$primary} 0%, {$primaryDark} 100%)",
            'gradient_secondary_135' => "linear-gradient(135deg, {$secondary} 0%, {$secondaryDark} 100%)",
            'gradient_header' => "linear-gradient(135deg, {$primary} 0%, {$secondary} 100%)",
            'gradient_flash_badge' => "linear-gradient(135deg, {$primaryLight} 0%, {$primary} 100%)",
            'gradient_hot_badge' => "linear-gradient(135deg, {$secondaryLight} 0%, {$secondary} 100%)",
            'gradient_flash_progress' => "linear-gradient(90deg, {$primaryLight} 0%, {$primary} 100%)",
        ];
    }

    public static function normalizeHex(?string $hex, string $default): string
    {
        $hex = trim((string) $hex);
        if ($hex === '' || ! preg_match('/^#?([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $hex)) {
            return $default;
        }

        if ($hex[0] !== '#') {
            $hex = '#' . $hex;
        }

        if (strlen($hex) === 4) {
            $hex = '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
        }

        return strtolower($hex);
    }

    public static function darken(string $hex, int $percent = 18): string
    {
        return self::adjustBrightness($hex, -$percent);
    }

    public static function lighten(string $hex, int $percent = 12): string
    {
        return self::adjustBrightness($hex, $percent);
    }

    public static function mixWithWhite(string $hex, int $whitePercent = 94): string
    {
        $hex = ltrim(self::normalizeHex($hex, '#000000'), '#');
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        $weight = max(0, min(100, $whitePercent)) / 100;
        $colorWeight = 1 - $weight;

        $r = (int) round($r * $colorWeight + 255 * $weight);
        $g = (int) round($g * $colorWeight + 255 * $weight);
        $b = (int) round($b * $colorWeight + 255 * $weight);

        return sprintf('#%02x%02x%02x', $r, $g, $b);
    }

    public static function toRgbString(string $hex): string
    {
        $hex = ltrim(self::normalizeHex($hex, '#000000'), '#');

        return sprintf(
            '%d, %d, %d',
            hexdec(substr($hex, 0, 2)),
            hexdec(substr($hex, 2, 2)),
            hexdec(substr($hex, 4, 2))
        );
    }

    private static function adjustBrightness(string $hex, int $percent): string
    {
        $hex = ltrim(self::normalizeHex($hex, '#000000'), '#');
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        $r = max(0, min(255, $r + (int) round(255 * ($percent / 100))));
        $g = max(0, min(255, $g + (int) round(255 * ($percent / 100))));
        $b = max(0, min(255, $b + (int) round(255 * ($percent / 100))));

        return sprintf('#%02x%02x%02x', $r, $g, $b);
    }
}
