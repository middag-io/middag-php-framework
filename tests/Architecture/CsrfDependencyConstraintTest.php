<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `symfony/security-csrf` and `symfony/security-core` are in `require` with the
 * same constraint, so Composer cannot resolve them on different lines and the
 * default composition carries the CSRF guarantee.
 *
 * @internal
 */
#[CoversNothing]
final class CsrfDependencyConstraintTest extends TestCase
{
    private const string CONSTRAINT = '^7.4 || ^8.1';

    #[Test]
    public function bothPackagesAreRequiredWithTheSameConstraint(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($composer['require'] ?? null);
        self::assertSame(self::CONSTRAINT, $composer['require']['symfony/security-csrf'] ?? null);
        self::assertSame(self::CONSTRAINT, $composer['require']['symfony/security-core'] ?? null);
        self::assertSame(
            $composer['require']['symfony/security-csrf'],
            $composer['require']['symfony/security-core'],
            'the two packages must not be resolvable on different lines',
        );
    }

    #[Test]
    public function theyAreNotOnlySuggestedNorOnlyForDevelopment(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        foreach (['symfony/security-csrf', 'symfony/security-core'] as $package) {
            self::assertArrayNotHasKey($package, $composer['suggest'] ?? [], $package);
            self::assertArrayNotHasKey($package, $composer['require-dev'] ?? [], $package);
        }
    }

    #[Test]
    public function theConstraintMatchesTheOtherSymfonyComponents(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($composer['require']['symfony/http-foundation'], $composer['require']['symfony/security-csrf']);
    }
}
