<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Tooling;

use FilesystemIterator;
use Normalizer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;

/**
 * The open-source framework must not leak proprietary product names: no file
 * under `src/` or `tests/` mentions one, in any letter case.
 *
 * @internal
 */
#[CoversNothing]
final class NoProprietaryNamesTest extends TestCase
{
    /**
     * Stored reversed so this file never contains a forbidden name itself.
     */
    private const array REVERSED_NAMES = [
        'ocileh',
    ];

    #[Test]
    public function noSourceOrTestFileNamesAProprietaryProduct(): void
    {
        $root = dirname(__DIR__, 2);
        $names = array_map('strrev', self::REVERSED_NAMES);
        $scanned = 0;
        $hits = [];

        foreach (['src', 'tests'] as $dir) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }

                $lines = file($file->getPathname(), FILE_IGNORE_NEW_LINES);
                if (false === $lines) {
                    continue;
                }

                ++$scanned;
                $relative = substr($file->getPathname(), strlen($root) + 1);

                foreach ($lines as $index => $line) {
                    foreach ($names as $name) {
                        if (str_contains($this->folded($line), $name)) {
                            $hits[] = sprintf('%s:%d', $relative, $index + 1);
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(0, $scanned, 'no file was scanned: the walk is broken');
        self::assertSame([], $hits, "proprietary product name found at:\n" . implode("\n", $hits));
    }

    #[Test]
    public function aDecomposedAccentFoldsLikeAComposedOne(): void
    {
        $folded = new ReflectionMethod($this, 'folded');

        self::assertSame('cafe', $folded->invoke($this, "CAFE\u{301}"));
        self::assertSame('cafe', $folded->invoke($this, "CAF\u{c9}"));
        self::assertSame('c', $folded->invoke($this, "C\u{327}"));
    }

    /**
     * The line in lower case with the accents of Latin vowels and the cedilla
     * taken off (after NFC normalisation), so an accented, decomposed or
     * upper-case spelling of a name still matches.
     */
    private function folded(string $line): string
    {
        // NFC first: a decomposed accent (letter plus combining mark) is one
        // character after it, so the table below matches both spellings.
        $line = Normalizer::normalize($line, Normalizer::FORM_C) ?: $line;

        return strtr(mb_strtolower($line, 'UTF-8'), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c',
        ]);
    }
}
