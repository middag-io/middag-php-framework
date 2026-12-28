<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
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
    /** A percent after a number is not the beginning of a value, as in `10%-20%`. */
    private const string VALUE = '/(?<!\d)%[\w.-]+%|\{\{\s*[\w.-]+\s*\}\}|\{\$a(?:->\w+)?\}/u';

    /** A value of ICU, simple or with a type, to its last brace: what is inside it is text, and not another value. */
    private const string ICU = '/(?<!\{)\{\s*(\w+)\s*(?:,(?:[^{}]|(\{(?:[^{}]|(?2))*+\}))*+)?\}/u';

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
     * @param array<string, string> $texts     the ones of the other language
     */
    public static function between(array $reference, array $texts): self
    {
        $values = [];

        foreach (array_intersect_key($reference, $texts) as $key => $text) {
            if (self::valuesOf($text) !== self::valuesOf($texts[$key])) {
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
        preg_match_all(self::ICU, $text, $icu);
        preg_match_all(self::VALUE, (string) preg_replace(self::ICU, '', $text), $found);
        $values = [
            ...array_map(static fn (string $name): string => '{' . $name . '}', $icu[1]),
            ...array_map(static fn (string $value): string => (string) preg_replace('/\s+/', '', $value), $found[0]),
        ];

        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }
}
