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

use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Kernel\Contract\ComponentNameResolverInterface;
use Middag\Framework\Kernel\Contract\FacadeLoaderInterface;
use Middag\Framework\Kernel\Contract\HostKernelInterface;
use Middag\Framework\Kernel\Contract\ModuleLoaderInterface;
use Middag\Framework\Kernel\Contract\ServiceLoaderInterface;
use Middag\Framework\Tests\Tooling\Fixture\Stability\MarkedExperimental;
use Middag\Framework\Tests\Tooling\Fixture\Stability\WithTwoMarks;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The `@experimental` types are a closed list: the six types the port classes
 * name (class E and the ports with one implementation). A type enters or leaves
 * the list only together with an edit of this test, of `API-STABILITY.md` and of
 * the changelog.
 *
 * @internal
 */
#[CoversNothing]
final class ExperimentalListTest extends TestCase
{
    private const array CLOSED_LIST = [
        TransactionManagerInterface::class,
        ComponentNameResolverInterface::class,
        FacadeLoaderInterface::class,
        HostKernelInterface::class,
        ModuleLoaderInterface::class,
        ServiceLoaderInterface::class,
    ];

    #[Test]
    public function theExperimentalTagsInSrcAreExactlyTheClosedList(): void
    {
        $scan = StabilityScanner::scan(dirname(__DIR__, 2) . '/src');

        self::assertSame(self::CLOSED_LIST, $scan['experimental']);
    }

    #[Test]
    public function theListInApiStabilityIsExactlyTheClosedList(): void
    {
        $document = (string) file_get_contents(dirname(__DIR__, 2) . '/API-STABILITY.md');
        $tagged = StabilityScanner::scan(dirname(__DIR__, 2) . '/src')['experimental'];

        self::assertSame([], StabilityScanner::drift($tagged, StabilityScanner::listed($document, 'Experimental types')));
        self::assertSame(self::CLOSED_LIST, StabilityScanner::listed($document, 'Experimental types'));
    }

    #[Test]
    public function noTypeIsBothListedAsPublicAndAsExperimental(): void
    {
        $document = (string) file_get_contents(dirname(__DIR__, 2) . '/API-STABILITY.md');

        self::assertSame([], array_values(array_intersect(
            StabilityScanner::listed($document, 'The public surface'),
            StabilityScanner::listed($document, 'Experimental types'),
        )));
    }

    #[Test]
    public function noTypeCarriesTwoStabilityAnnotations(): void
    {
        $scan = StabilityScanner::scan(dirname(__DIR__, 2) . '/src');

        self::assertSame([], $scan['multiple']);
        self::assertSame([], array_values(array_intersect($scan['api'], $scan['experimental'])));
    }

    #[Test]
    public function theScannerTellsExperimentalFromApiOnAFixture(): void
    {
        $scan = StabilityScanner::scan(__DIR__ . '/Fixture/Stability');

        self::assertSame([MarkedExperimental::class], $scan['experimental']);
        self::assertSame([WithTwoMarks::class], $scan['multiple']);
    }
}
