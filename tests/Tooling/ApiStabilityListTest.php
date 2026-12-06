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

use Middag\Framework\Tests\Tooling\Fixture\Stability\MarkedApi;
use Middag\Framework\Tests\Tooling\Fixture\Stability\MarkedExperimental;
use Middag\Framework\Tests\Tooling\Fixture\Stability\MarkedInternal;
use Middag\Framework\Tests\Tooling\Fixture\Stability\WithoutAMark;
use Middag\Framework\Tests\Tooling\Fixture\Stability\WithTwoMarks;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The public surface listed in API-STABILITY.md is exactly the set of types
 * tagged `@api` in src/: a promotion, a demotion or a new `@api` type that the
 * file does not list fails here. Every type carries exactly one of `@api` and
 * `@internal`; a type with no mark, or with two, fails too (an `@experimental`
 * tag, a retired tier, fails ExperimentalListTest).
 *
 * @internal
 */
#[CoversNothing]
final class ApiStabilityListTest extends TestCase
{
    #[Test]
    public function theListedPublicSurfaceIsExactlyTheApiTypesInSrc(): void
    {
        $tagged = StabilityScanner::scan(dirname(__DIR__, 2) . '/src')['api'];
        $listed = StabilityScanner::listed($this->document(), 'The public surface');

        self::assertNotEmpty($tagged, 'no @api type found: the scan is broken');
        self::assertSame([], StabilityScanner::drift($tagged, $listed));
    }

    #[Test]
    public function everyTypeInSrcCarriesExactlyOneStabilityMark(): void
    {
        $scan = StabilityScanner::scan(dirname(__DIR__, 2) . '/src');

        self::assertSame([], $scan['unmarked'], 'types with no @api or @internal mark');
        self::assertSame([], $scan['multiple'], 'types with more than one stability mark');
    }

    #[Test]
    public function aTypeWithNoMarkAndATypeWithTwoMarksAreReported(): void
    {
        $scan = StabilityScanner::scan(__DIR__ . '/Fixture/Stability');

        self::assertSame([WithoutAMark::class], $scan['unmarked']);
        self::assertSame([WithTwoMarks::class], $scan['multiple']);
        self::assertSame([MarkedApi::class], $scan['api']);
        self::assertSame([MarkedExperimental::class], $scan['experimental']);
        self::assertSame([MarkedInternal::class], $scan['internal']);
    }

    #[Test]
    public function aListThatDiffersFromTheTagsIsReported(): void
    {
        $tagged = ['Middag\Framework\A', 'Middag\Framework\B'];

        self::assertSame([], StabilityScanner::drift($tagged, $tagged));
        self::assertCount(1, StabilityScanner::drift($tagged, ['Middag\Framework\A']));
        self::assertCount(1, StabilityScanner::drift(['Middag\Framework\A'], $tagged));
        self::assertNotSame([], StabilityScanner::drift($tagged, [...$tagged, 'Middag\Framework\A']));
    }

    private function document(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/API-STABILITY.md');
    }
}
