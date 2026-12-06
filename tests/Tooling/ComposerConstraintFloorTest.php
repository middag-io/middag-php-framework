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

/**
 * A constraint states the lowest version the code works on.
 *
 * @internal
 */
#[CoversNothing]
final class ComposerConstraintFloorTest extends TestCase
{
    #[Test]
    public function deprecationContractsAcceptsTheTwoFiveFloor(): void
    {
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $constraint = $composer['require']['symfony/deprecation-contracts'] ?? null;

        self::assertIsString($constraint);
        $branches = array_map('trim', preg_split('/\s*\|\|?\s*/', $constraint) ?: []);

        self::assertSame(['^2.5', '^3.0'], $branches);
    }

    #[Test]
    public function srcNeverCallsTriggerDeprecation(): void
    {
        $callers = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src', RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ('php' === $file->getExtension() && str_contains((string) file_get_contents($file->getPathname()), 'trigger_deprecation(')) {
                $callers[] = $file->getPathname();
            }
        }

        self::assertSame([], $callers, 'A call of trigger_deprecation() needs the floor of the version that has it.');
    }
}
