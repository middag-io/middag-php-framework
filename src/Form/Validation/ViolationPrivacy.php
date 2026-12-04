<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Validation;

use Stringable;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * The one rule for which violation placeholders never leave the server, shared
 * by the form engine and the HTTP validation answer so the two cannot drift.
 *
 * A placeholder is private when its value is posted input or a server detail:
 * `value` (the input), `file` (a temp path), a comparison against another
 * property (`compared_value`, set next to `compared_value_path`). A private placeholder is dropped from
 * the params and renders in the text as the neutral `…`, or as the property
 * path when the value came from another field (the message names the field).
 *
 * @internal
 */
final class ViolationPrivacy
{
    /** What stands in for a private value that has no field to name. */
    public const string NEUTRAL = '…';

    /**
     * The text that replaces each private placeholder, by name (no delimiters).
     *
     * @param array<int|string, mixed> $params
     *
     * @return array<string, string>
     */
    public static function masks(array $params): array
    {
        $byName = [];

        foreach ($params as $key => $value) {
            $byName[self::name($key)] = $value;
        }

        $masks = ['value' => self::NEUTRAL, 'file' => self::NEUTRAL];

        if (isset($byName['compared_value_path'])) {
            $path = self::text($byName['compared_value_path']) ?? self::NEUTRAL;
            $masks['compared_value'] = $path;
            $masks['compared_value_type'] = self::NEUTRAL;
        }

        return $masks;
    }

    /**
     * The placeholder name without Symfony's `{{ }}` or `%` delimiters.
     */
    public static function name(int|string $key): string
    {
        return trim((string) $key, '{}% ');
    }

    /**
     * The params without the private placeholders.
     *
     * @param array<int|string, mixed> $params
     * @param array<string, string>    $masks
     *
     * @return array<int|string, mixed>
     */
    public static function withoutPrivate(array $params, array $masks): array
    {
        return array_filter($params, static fn (int|string $key): bool => !isset($masks[self::name($key)]), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The params with every masked placeholder holding its mask, for an
     * interpolation that must not echo the private value.
     *
     * @param array<int|string, mixed> $params
     * @param array<string, string>    $masks
     *
     * @return array<int|string, mixed>
     */
    public static function masked(array $params, array $masks): array
    {
        foreach ($params as $key => $value) {
            $name = self::name($key);

            if (isset($masks[$name])) {
                $params[$key] = $masks[$name];
            }
        }

        return $params;
    }

    /**
     * The message rendered from its untranslated template with the masked
     * params, as Symfony renders it (plural forms included); null when the
     * template names no masked placeholder, so the message the validator
     * resolved can stay as it is.
     *
     * @param array<int|string, mixed> $params
     * @param array<string, string>    $masks
     */
    public static function render(string $template, array $params, array $masks, ?int $plural = null): ?string
    {
        if (!self::mentionsMasked($template, $masks)) {
            return null;
        }

        $replace = [];

        foreach (self::masked($params, $masks) as $key => $value) {
            $text = self::text($value);

            if ($text !== null) {
                $replace[(string) $key] = $text;
            }
        }

        if ($plural !== null) {
            $replace['%count%'] = (string) $plural;
        }

        return (new IdentityTranslator())->trans($template, $replace);
    }

    /**
     * @param array<string, string> $masks
     */
    private static function mentionsMasked(string $template, array $masks): bool
    {
        foreach (array_keys($masks) as $name) {
            if (str_contains($template, '{{ ' . $name . ' }}') || str_contains($template, '%' . $name . '%')) {
                return true;
            }
        }

        return false;
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) || $value instanceof Stringable ? (string) $value : null;
    }
}
