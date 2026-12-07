<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Contract;

use LogicException;
use Middag\Framework\Kernel\Contract\FacadeInterface;
use Middag\Framework\Kernel\Contract\FacadeLoaderInterface;
use Middag\Framework\Tests\Fixture\Discovery\src\WidgetFacade;
use Middag\Framework\Tests\Kernel\Contract\Fixture\ShortNameFacadeLoader;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterFacade;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The contract of `FacadeLoaderInterface::getDefinitions()` on a host-like
 * loader: classes keyed by short name, the same class found twice is no
 * collision, and two classes with one short name are refused naming both.
 *
 * @internal
 */
#[CoversNothing]
final class FacadeLoaderContractTest extends TestCase
{
    #[Test]
    public function eachClassIsKeyedByItsShortName(): void
    {
        self::assertSame(
            ['WidgetFacade' => WidgetFacade::class, 'GreeterFacade' => GreeterFacade::class],
            $this->loader([WidgetFacade::class, GreeterFacade::class])->getDefinitions(),
        );
    }

    #[Test]
    public function theSameClassFoundTwiceIsNoCollision(): void
    {
        self::assertSame(['WidgetFacade' => WidgetFacade::class], $this->loader([WidgetFacade::class, WidgetFacade::class])->getDefinitions());
    }

    #[Test]
    public function twoClassesWithOneShortNameAreRefusedNamingBoth(): void
    {
        $twin = Fixture\WidgetFacade::class;

        try {
            $this->loader([WidgetFacade::class, $twin])->getDefinitions();
            self::fail('The collision was kept in silence.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString(WidgetFacade::class, $logicException->getMessage());
            self::assertStringContainsString($twin, $logicException->getMessage());
        }
    }

    /**
     * @param list<class-string<FacadeInterface>> $found
     */
    private function loader(array $found): FacadeLoaderInterface
    {
        return new ShortNameFacadeLoader($found);
    }
}
