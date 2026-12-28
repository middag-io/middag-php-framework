<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Fixture;

/**
 * What the React client does with the conditions of a form: a copy of
 * `evaluateCondition()` (`base/utils/conditions.ts`), `isFieldVisible()`
 * (`base/form/form-utils.ts`) and the submission of `FormPanelBlock.tsx`, of
 * `middag-io/middag-react`. It is the reference of the server, so it changes only
 * when the client does.
 *
 * It reads the fields as they arrive on the page, `{key, component, props}`.
 *
 * @internal
 */
final class ScreenForm
{
    /** The value of a key that the screen does not have. */
    public const string UNDEFINED = "\0undefined";

    /**
     * What the screen sends: the fields that it shows, an empty text as null.
     *
     * @param list<array{key: string, component: string, props: array<string, mixed>}> $fields
     * @param array<string, mixed>                                                     $typed  what the person typed; the others are empty
     *
     * @return array<string, mixed>
     */
    public static function submit(array $fields, array $typed): array
    {
        $held = [];

        foreach ($fields as $field) {
            $held[$field['key']] = $typed[$field['key']] ?? match ($field['component']) {
                'int', 'float', 'slider', 'duration' => null,
                'checkbox', 'switch' => false,
                'multiselect', 'tags' => [],
                default => '',
            };
        }

        $sent = [];

        foreach ($fields as ['key' => $key, 'props' => $props]) {
            if (isset($props['hiddenWhen']) && self::holds($props['hiddenWhen'], $held)) {
                continue;
            }

            if (isset($props['visibleWhen']) && !self::holds($props['visibleWhen'], $held)) {
                continue;
            }

            $sent[$key] = $held[$key] === '' && !$props['required'] ? null : $held[$key];
        }

        return $sent;
    }

    /**
     * @param array{field: string, operator: string, value: list<string>|string} $condition as it arrives on the page
     * @param array<string, mixed>                                               $held
     */
    public static function holds(array $condition, array $held): bool
    {
        $value = array_key_exists($condition['field'], $held) ? $held[$condition['field']] : self::UNDEFINED;
        $expected = $condition['value'];
        $isNothing = $value === self::UNDEFINED || $value === null;

        return match ($condition['operator']) {
            'equals' => self::string($value) === self::string($expected),
            'not_equals' => self::string($value) !== self::string($expected),
            'in' => is_array($expected) && in_array(self::string($value), $expected, true),
            'not_in' => is_array($expected) && !in_array(self::string($value), $expected, true),
            'truthy' => !$isNothing && (bool) $value,
            'falsy' => $isNothing || !$value,
            'exists' => !$isNothing,
            'empty' => $isNothing || $value === '' || $value === [],
            default => false,
        };
    }

    /** The `String()` of JavaScript. */
    private static function string(mixed $value): string
    {
        return match (true) {
            $value === self::UNDEFINED => 'undefined',
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => implode(',', array_map(static fn (mixed $entry): string => $entry === null ? '' : self::string($entry), $value)),
            default => (string) $value,
        };
    }
}
