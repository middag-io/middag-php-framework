<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Translation;

/**
 * What the texts of one language have different from the ones of the reference
 * language: the keys that are missing, the keys that are left over, and the
 * texts whose values are not the same, such as `%day%` in one and `%dia%` in
 * the other.
 *
 * A value is written as Symfony does (`%name%`, `{{ name }}`), as ICU does
 * (`{name}`, `{count, plural, …}`), or as Moodle does (`{$a}`, `{$a->name}`).
 * How many times it appears is not compared, because a language has its own
 * number of plural forms.
 *
 * `middag:translations:compare` does it for a folder of files. A product whose
 * texts are in another place gives them here, in a test of its own.
 *
 * @api
 */
final readonly class CatalogueComparison
{
    /** `10%-20%` has no value: after a number, one needs a letter. */
    private const string VALUE = '/(?:(?<!\d)%[\w.-]+%|%(?=[\w.-]*\p{L})[\w.-]+%)|\{\{\s*[\w.-]+\s*\}\}|\{\$a(?:->\w+)?\}/u';

    /** The types of ICU whose braces hold a text of each case, which has values of its own. */
    private const array CHOICES = ['plural', 'select', 'selectordinal'];

    /**
     * @param list<string> $missing keys that only the reference has
     * @param list<string> $extra   keys that the reference does not have
     * @param list<string> $values  keys of both, whose texts receive different values
     */
    private function __construct(
        public array $missing,
        public array $extra,
        public array $values,
    ) {}

    /**
     * @param array<string, string> $reference the texts of the reference language, by key
     * @param array<string, string> $texts     the ones of the other language; an empty one is missing, when the reference has a text
     * @param bool                  $printf    whether the values are the ones of `sprintf()` too, such as `%s` and `%1$d`, as in the texts of WordPress
     */
    public static function between(array $reference, array $texts, bool $printf = false): self
    {
        $texts = array_filter($texts, static fn (string $text, int|string $key): bool => trim($text) !== '' || trim($reference[$key] ?? '') === '', ARRAY_FILTER_USE_BOTH);
        $values = [];

        foreach (array_intersect_key($reference, $texts) as $key => $text) {
            if (self::valuesOf($text) !== self::valuesOf($texts[$key]) || ($printf && self::printfOf($text) !== self::printfOf($texts[$key]))) {
                $values[] = (string) $key;
            }
        }

        return new self(
            array_map(strval(...), array_keys(array_diff_key($reference, $texts))),
            array_map(strval(...), array_keys(array_diff_key($texts, $reference))),
            $values,
        );
    }

    public function isSame(): bool
    {
        return $this->missing === [] && $this->extra === [] && $this->values === [];
    }

    /**
     * @return list<string>
     */
    private static function valuesOf(string $text): array
    {
        preg_match_all(self::VALUE, $text, $found);
        $values = array_map(static fn (string $value): string => (string) preg_replace('/\s+/', '', $value), $found[0]);
        self::icu((string) preg_replace(self::VALUE, '', $text), 0, false, $values);

        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }

    /**
     * The values of `sprintf()`, each with its place: `%s` in the second place is
     * `%2$s`. The forms of a plural, which a bar divides, count from the start
     * again, and a form such as "one item" may leave the number out.
     *
     * @return list<string>
     */
    private static function printfOf(string $text): array
    {
        $values = [];

        foreach (explode('|', $text) as $form) {
            preg_match_all('/%%(*SKIP)(*F)|%(?:(\d+)\$)?[-+0]*\d*(?:\.\d+)?([bcdeEfFgGosuxX])/', $form, $found, PREG_SET_ORDER);
            $place = 0;

            foreach ($found as $value) {
                $values[] = sprintf('%d%s', $value[1] !== '' ? (int) $value[1] : ++$place, $value[2]);
            }
        }

        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }

    /**
     * Adds the names of the ICU values from `$at` to the end of the text, or to
     * the brace that closes it when it is the text of a case, and says where it
     * stopped. A brace between quotes, inside a case, is text.
     *
     * @param list<string> $values
     */
    private static function icu(string $text, int $at, bool $case, array &$values): int
    {
        for ($length = strlen($text); $at < $length; ++$at) {
            if ($case && $text[$at] === "'" && in_array($text[$at + 1] ?? '', ['{', '}'], true)) {
                $at = strpos($text, "'", $at + 1) ?: $length;
            } elseif ($case && $text[$at] === '}') {
                return $at;
            } elseif ($text[$at] === '{' && preg_match('/\G\{\s*(\w+)\s*(?:\}|,\s*(\w+)\s*,?)/u', $text, $value, 0, $at) === 1) {
                $values[] = '{' . $value[1] . '}';
                $at += strlen($value[0]) - 1;

                if (isset($value[2])) {
                    $at = self::type($text, $at + 1, in_array($value[2], self::CHOICES, true), $values);
                }
            }
        }

        return $length;
    }

    /**
     * Reads what comes after the type of a value, to the brace that closes it.
     *
     * @param list<string> $values
     */
    private static function type(string $text, int $at, bool $cases, array &$values): int
    {
        for ($length = strlen($text), $depth = 0; $at < $length; ++$at) {
            if ($text[$at] === '{' && $cases) {
                $at = self::icu($text, $at + 1, true, $values);
            } elseif ($text[$at] === '{') {
                ++$depth;
            } elseif ($text[$at] === '}' && $depth-- === 0) {
                return $at;
            }
        }

        return $length;
    }
}
