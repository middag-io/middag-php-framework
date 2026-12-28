<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Schema;

use Middag\Framework\Database\Schema\MigrationRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * FW-017: migrations only move forward. The runner has no down, rollback or
 * downgrade method, and upgrade() never reaches a destructive DDL call.
 *
 * @internal
 */
#[CoversClass(MigrationRunner::class)]
final class MigrationRunnerForwardOnlyTest extends TestCase
{
    private const array DESTRUCTIVE = ['dropTable', 'dropColumn', 'dropIndex'];

    #[Test]
    public function theRunnerHasNoBackwardMethod(): void
    {
        foreach ((new ReflectionClass(MigrationRunner::class))->getMethods() as $method) {
            self::assertDoesNotMatchRegularExpression(
                '/down|rollback|revert|downgrade|reset|drop/i',
                $method->getName(),
                'MigrationRunner::' . $method->getName() . '() looks like a backward step',
            );
        }
    }

    #[Test]
    public function upgradeAndItsHelpersNeverCallADestructiveDdlMethod(): void
    {
        foreach (['upgradeTo', 'upgrade', 'install', 'addMissingIndexes', 'onUpgrade'] as $name) {
            $source = $this->source(new ReflectionMethod(MigrationRunner::class, $name));

            foreach (self::DESTRUCTIVE as $destructive) {
                self::assertStringNotContainsString($destructive, $source, $name . '() calls ' . $destructive . '()');
            }
        }
    }

    private function source(ReflectionMethod $method): string
    {
        $lines = file((string) $method->getFileName());
        self::assertIsArray($lines);

        $code = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        // Strip comments so prose about "never drops" does not trip the check.
        return preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $code) ?? $code;
    }
}
