<?php

namespace App\Support;

/**
 * Adds explicit Outlook-safe dimensions to PSM logo images inside stored email HTML.
 * Only logo <img> tags are rewritten. Surrounding markup, placeholders, and other images stay as they are.
 */
class EmailLogoMarkup
{
    private const LOGO_STYLE = 'width: 200px; max-width: 100%; height: auto; display: block; margin: 0 auto; border: 0;';

    private const PREVIOUS_STYLE = 'max-width: 200px; height: auto;';

    /**
     * Style properties this fix owns. Any other declaration on the logo image is kept.
     *
     * @var list<string>
     */
    private const OWNED_STYLE_PROPERTIES = [
        'width',
        'max-width',
        'height',
        'display',
        'margin',
        'border',
    ];

    public static function apply(string $html): string
    {
        return self::transform($html, revert: false);
    }

    public static function revert(string $html): string
    {
        return self::transform($html, revert: true);
    }

    private static function transform(string $html, bool $revert): string
    {
        $updated = preg_replace_callback(
            '/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i',
            function (array $matches) use ($revert): string {
                $tag = $matches[0];
                if (! self::isPsmLogoTag($tag)) {
                    return $tag;
                }

                $normalized = self::normalizeTag($tag, $revert);

                return $normalized ?? $tag;
            },
            $html
        );

        return is_string($updated) ? $updated : $html;
    }

    private static function isPsmLogoTag(string $tag): bool
    {
        return str_contains($tag, 'logo-white.png') || str_contains($tag, '$logo_url');
    }

    private static function normalizeTag(string $tag, bool $revert): ?string
    {
        $selfClosing = (bool) preg_match('/\/\s*>$/', $tag);

        $inner = preg_replace('/^<img\b/i', '', $tag, 1);
        if (! is_string($inner)) {
            return null;
        }
        $inner = preg_replace('/\s*\/?\s*>$/', '', $inner, 1);
        if (! is_string($inner)) {
            return null;
        }

        preg_match_all(
            '/([^\s=\/]+)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/',
            $inner,
            $matches,
            PREG_SET_ORDER
        );

        if ($matches === []) {
            return null;
        }

        $preserved = [];
        $styleValue = '';

        foreach ($matches as $match) {
            $name = strtolower($match[1]);
            if ($name === 'width' || $name === 'height') {
                continue;
            }
            if ($name === 'style') {
                $styleValue = trim($match[2], "\"'");
                continue;
            }
            $preserved[] = $match[0];
        }

        $style = self::styleValue($styleValue, $revert);
        $attributes = $preserved;

        if (! $revert) {
            $attributes[] = 'width="200"';
            $attributes[] = 'height="51"';
        }

        $attributes[] = 'style="'.$style.'"';

        return '<img '.implode(' ', $attributes).($selfClosing ? ' />' : '>');
    }

    private static function styleValue(string $existing, bool $revert): string
    {
        $extra = [];

        foreach (explode(';', $existing) as $declaration) {
            $declaration = trim($declaration);
            if ($declaration === '' || ! str_contains($declaration, ':')) {
                continue;
            }

            [$property] = explode(':', $declaration, 2);
            if (in_array(strtolower(trim($property)), self::OWNED_STYLE_PROPERTIES, true)) {
                continue;
            }

            $extra[] = $declaration;
        }

        $fixed = $revert ? self::PREVIOUS_STYLE : self::LOGO_STYLE;
        $fixed = rtrim($fixed, '; ');

        if ($extra !== []) {
            $fixed .= '; '.implode('; ', $extra);
        }

        return $fixed.';';
    }
}
