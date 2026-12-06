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

use Middag\Framework\Tests\Tooling\Fixture\Stability\MarkedExperimental;
use Middag\Framework\Tests\Tooling\Fixture\Stability\WithTwoMarks;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The framework has no experimental tier (FW-024, amendment of 2026-12-06):
 * every decided type is `@api` or `@internal`. This guard fails when an
 * `@experimental` tag appears in `src/` or a type is listed under
 * "Experimental types" in `API-STABILITY.md`.
 *
 * @internal
 */
#[CoversNothing]
final class ExperimentalListTest extends TestCase
{
    #[Test]
    public function noTypeInSrcIsTaggedExperimental(): void
    {
        $scan = StabilityScanner::scan(dirname(__DIR__, 2) . '/src');

        self::assertSame([], $scan['experimental'], 'the experimental tier is retired: tag these types @api or @internal');
    }

    #[Test]
    public function apiStabilityListsNoExperimentalType(): void
    {
        $document = (string) file_get_contents(dirname(__DIR__, 2) . '/API-STABILITY.md');

        self::assertSame([], StabilityScanner::listed($document, 'Experimental types'));
    }

    #[Test]
    public function noTypeCarriesTwoStabilityAnnotations(): void
    {
        $scan = StabilityScanner::scan(dirname(__DIR__, 2) . '/src');

        self::assertSame([], $scan['multiple']);
    }

    #[Test]
    public function theScannerFindsAnExperimentalTagOnAFixture(): void
    {
        $scan = StabilityScanner::scan(__DIR__ . '/Fixture/Stability');

        self::assertSame([MarkedExperimental::class], $scan['experimental']);
        self::assertSame([WithTwoMarks::class], $scan['multiple']);
    }
}
