<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function class_exists;
use function enum_exists;
use function file_get_contents;
use function implode;
use function interface_exists;
use function preg_match_all;
use function trait_exists;

/**
 * Every `Middag\Framework\...` name written in a PHP block of the README
 * resolves to a real class, interface, trait or enum.
 *
 * @internal
 */
#[CoversNothing]
final class ReadmeNamesTest extends TestCase
{
    #[Test]
    public function everyFrameworkNameInTheReadmePhpBlocksResolves(): void
    {
        $readme = file_get_contents(__DIR__ . '/../README.md');
        self::assertIsString($readme);

        preg_match_all('/```php\R(.*?)```/s', $readme, $blocks);
        self::assertNotEmpty($blocks[1], 'The README has no PHP code blocks.');

        $names = [];
        foreach ($blocks[1] as $block) {
            preg_match_all('/Middag\\\Framework(?:\\\[A-Za-z0-9_]+)+/', $block, $found);
            foreach ($found[0] as $name) {
                $names[$name] = true;
            }
        }

        self::assertNotEmpty($names, 'The README PHP blocks name no Middag\Framework type.');

        $missing = [];
        foreach (array_keys($names) as $name) {
            if (!class_exists($name) && !interface_exists($name) && !trait_exists($name) && !enum_exists($name)) {
                $missing[] = $name;
            }
        }

        self::assertSame([], $missing, 'README names that do not resolve: ' . implode(', ', $missing));
    }
}
