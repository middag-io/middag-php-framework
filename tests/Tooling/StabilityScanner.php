<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Tooling;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Reads the stability mark of every type under a source directory and the lists
 * of `API-STABILITY.md`.
 *
 * A type carries exactly one class-level mark: `@api`, `@internal` or
 * `@experimental`. Attributes may stand between the docblock and the type, also
 * with a list in their arguments.
 *
 * @internal
 */
final class StabilityScanner
{
    private const string DECLARATION = '~/\*\*((?:(?!\*/).)*?)\*/\s*(?:#\[(?:[^\[\]]|\[[^\]]*\])*\]\s*)*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)~s';

    private const string ANY_DECLARATION = '~^(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)~m';

    private const string MARK = '~^\s*\*\s*@(api|internal|experimental)\b~m';

    /**
     * @return array{api: list<string>, internal: list<string>, experimental: list<string>, unmarked: list<string>, multiple: list<string>}
     */
    public static function scan(string $directory): array
    {
        $result = ['api' => [], 'internal' => [], 'experimental' => [], 'unmarked' => [], 'multiple' => []];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());
            if (1 !== preg_match('/^namespace ([^;]+);/m', $code, $namespace)) {
                continue;
            }

            $documented = [];
            preg_match_all(self::DECLARATION, $code, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $documented[$match[2]] = $match[1];
            }

            preg_match_all(self::ANY_DECLARATION, $code, $declared);
            foreach ($declared[1] as $name) {
                $type = $namespace[1] . '\\' . $name;
                preg_match_all(self::MARK, $documented[$name] ?? '', $marks);
                $kinds = array_values(array_unique($marks[1]));

                if (1 === \count($kinds)) {
                    $result[$kinds[0]][] = $type;
                } elseif ([] === $kinds) {
                    $result['unmarked'][] = $type;
                } else {
                    $result['multiple'][] = $type;
                }
            }
        }

        foreach ($result as &$types) {
            $types = array_values(array_unique($types));
            sort($types);
        }

        return $result;
    }

    /**
     * The types listed as bullets (a backticked class name) under a `## ` heading
     * of the document, up to the next `## ` heading.
     *
     * @return list<string>
     */
    public static function listed(string $document, string $heading): array
    {
        $start = strpos($document, "\n## " . $heading . "\n");
        if (false === $start) {
            return [];
        }

        $end = strpos($document, "\n## ", $start + 1);
        $section = substr($document, $start, false === $end ? null : $end - $start);

        preg_match_all('/^- `(Middag\\\Framework\\\[^`]+)`$/m', $section, $matches);

        $types = $matches[1];
        sort($types);

        return $types;
    }

    /**
     * The differences between what the tags say and what the list says.
     *
     * @param list<string> $tagged
     * @param list<string> $listed
     *
     * @return list<string> one line per difference; empty when they agree
     */
    public static function drift(array $tagged, array $listed): array
    {
        $problems = [];

        foreach (array_diff($tagged, $listed) as $type) {
            $problems[] = $type . ' is tagged but missing from the list';
        }

        foreach (array_diff($listed, $tagged) as $type) {
            $problems[] = $type . ' is listed but not tagged';
        }

        if (\count($listed) !== \count(array_unique($listed))) {
            $problems[] = 'a type is listed twice';
        }

        return $problems;
    }
}
