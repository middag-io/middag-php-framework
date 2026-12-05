<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Tests\Conformance\Support\KitClasses;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Every conformance kit class has a subclass in `tests/Conformance/` that runs in
 * the normal test run, so a kit nobody runs cannot ship.
 *
 * @internal
 */
#[CoversNothing]
final class KitCoverageTest extends TestCase
{
    #[Test]
    public function theKitClassesWereFound(): void
    {
        self::assertGreaterThanOrEqual(22, \count(KitClasses::all()));
    }

    /**
     * @param class-string $kit
     */
    #[Test]
    #[DataProvider('kits')]
    public function everyKitClassHasASubclassInTheSuite(string $kit): void
    {
        $subclasses = [];

        foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
            $class = __NAMESPACE__ . '\\' . basename($file, '.php');

            if (class_exists($class) && is_subclass_of($class, $kit) && !(new ReflectionClass($class))->isAbstract()) {
                $subclasses[] = $class;
            }
        }

        self::assertNotSame([], $subclasses, $kit . ' has no concrete subclass in tests/Conformance.');
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function kits(): iterable
    {
        foreach (KitClasses::all() as $kit) {
            yield (new ReflectionClass($kit))->getShortName() => [$kit];
        }
    }
}
