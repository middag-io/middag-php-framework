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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * The "Pieces" table of FW-024 names every conformance kit the framework
 * ships, and only those: a kit added under `src/<Concern>/Conformance` without
 * its row, or a row left behind by a removed kit, fails here.
 *
 * @internal
 */
#[CoversNothing]
final class ConformanceKitTableTest extends TestCase
{
    private const string DECISION = '/docs/decisions/FW-024-ports-stability-and-conformance-kit.md';

    #[Test]
    public function thePiecesTableListsEveryKitOfSrcOnce(): void
    {
        $rows = $this->rows();
        $kits = $this->kits();

        self::assertNotEmpty($rows, 'no kit row found under "**Pieces.**": the parse is broken');
        self::assertSame(array_values(array_unique($rows)), $rows, 'a kit has more than one row');
        sort($rows);

        self::assertSame([], array_values(array_diff($kits, $rows)), 'in src but missing from the FW-024 Pieces table');
        self::assertSame([], array_values(array_diff($rows, $kits)), 'in the FW-024 Pieces table but not a kit in src');
    }

    /**
     * @return list<string> the kit classes of the table, relative to `Middag\Framework\`, in table order
     */
    private function rows(): array
    {
        $document = (string) file_get_contents(dirname(__DIR__, 2) . self::DECISION);
        $start = strpos($document, '**Pieces.**');
        self::assertNotFalse($start, 'FW-024 has no "**Pieces.**" table');
        $end = strpos($document, "\n\n", (int) strpos($document, "\n|", $start) + 1);
        $table = substr($document, $start, false === $end ? null : $end - $start);

        // Any amount of space around a bar: a row is read whatever its padding.
        preg_match_all('/^\|\s*[^|`]+?\s*\|\s*`([A-Za-z\\\]+)`\s*\|/m', $table, $matches);

        return $matches[1];
    }

    /**
     * @return list<string> the kit classes under `src` (abstract subclasses of
     *                      TestCase in a `Conformance` namespace that hold a
     *                      `#[Test]` clause, found by reflection whatever their
     *                      modifiers), relative to `Middag\Framework\`
     */
    private function kits(): array
    {
        $src = dirname(__DIR__, 2) . '/src';
        $kits = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src)) as $file) {
            if ('php' !== $file->getExtension() || !str_contains($file->getPath() . '/', '/Conformance/')) {
                continue;
            }

            $relative = str_replace('/', '\\', substr($file->getPathname(), \strlen($src) + 1, -4));
            $class = 'Middag\Framework\\' . $relative;

            if (!class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            // A shared base with no clause, such as AccessConformanceFixture, is not a kit.
            if ($reflection->isAbstract() && $reflection->isSubclassOf(TestCase::class) && $this->holdsAClause($reflection)) {
                $kits[] = $relative;
            }
        }

        sort($kits);

        return $kits;
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private function holdsAClause(ReflectionClass $class): bool
    {
        foreach ($class->getMethods() as $method) {
            if ([] !== $method->getAttributes(Test::class)) {
                return true;
            }
        }

        return false;
    }
}
