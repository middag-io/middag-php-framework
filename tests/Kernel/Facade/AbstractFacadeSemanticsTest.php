<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Facade;

use BadMethodCallException;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;

/**
 * Cache, swap and magic-call semantics of the facade base.
 *
 * @internal
 */
#[CoversClass(AbstractFacade::class)]
final class AbstractFacadeSemanticsTest extends TestCase
{
    protected function setUp(): void
    {
        AbstractFacade::reset();
    }

    protected function tearDown(): void
    {
        AbstractFacade::reset();
    }

    #[Test]
    public function disableCacheDropsAnAlreadyResolvedInstance(): void
    {
        $container = $this->countingContainer();
        AbstractFacade::setFacadeContainer($container);

        $first = SemanticsFacade::getFacadeRoot();
        AbstractFacade::disableCache();
        $second = SemanticsFacade::getFacadeRoot();

        self::assertNotSame($first, $second);
        self::assertSame(2, $container->gets);
    }

    #[Test]
    public function swapWinsOverTheContainerWithCacheDisabled(): void
    {
        $container = $this->countingContainer();
        AbstractFacade::setFacadeContainer($container);
        AbstractFacade::disableCache();

        $fake = new stdClass();
        SemanticsFacade::swap($fake);

        self::assertSame($fake, SemanticsFacade::getFacadeRoot());
        self::assertSame($fake, SemanticsFacade::getFacadeRoot());
        self::assertSame(0, $container->gets);
    }

    #[Test]
    public function disableCacheDropsAnEarlierSwap(): void
    {
        $container = $this->countingContainer();
        AbstractFacade::setFacadeContainer($container);

        $fake = new stdClass();
        SemanticsFacade::swap($fake);
        AbstractFacade::disableCache();

        self::assertNotSame($fake, SemanticsFacade::getFacadeRoot());
        self::assertSame(1, $container->gets);
    }

    #[Test]
    public function aMissingMethodReachesTheRootMagicCall(): void
    {
        SemanticsFacade::swap(new MagicRoot());

        self::assertSame('anything:1,2', SemanticsFacade::anything(1, 2)); // @phpstan-ignore staticMethod.notFound
    }

    #[Test]
    public function aDeclaredMethodIsCalledDirectlyEvenWithMagicCall(): void
    {
        SemanticsFacade::swap(new MagicRoot());

        self::assertSame('declared', SemanticsFacade::declared()); // @phpstan-ignore staticMethod.notFound
    }

    #[Test]
    public function aMissingMethodWithoutMagicCallThrows(): void
    {
        SemanticsFacade::swap(new stdClass());

        $this->expectException(BadMethodCallException::class);
        SemanticsFacade::anything(); // @phpstan-ignore staticMethod.notFound
    }

    #[Test]
    public function aNonPublicMethodReachesTheRootMagicCall(): void
    {
        SemanticsFacade::swap(new MagicRoot());

        self::assertSame('hidden:1', SemanticsFacade::hidden(1)); // @phpstan-ignore staticMethod.notFound
    }

    #[Test]
    public function aNonPublicMethodWithoutMagicCallThrowsBadMethodCall(): void
    {
        SemanticsFacade::swap(new PlainRoot());

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('Method [hidden] is not public on');
        SemanticsFacade::hidden(); // @phpstan-ignore staticMethod.notFound
    }

    /**
     * @return ContainerInterface&object{gets: int}
     */
    private function countingContainer(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public int $gets = 0;

            public function get(string $id): mixed
            {
                ++$this->gets;

                return new stdClass();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
    }
}

/**
 * @internal
 */
final class SemanticsFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): string
    {
        return 'semantics.root';
    }
}

/**
 * @internal
 */
final class MagicRoot
{
    /**
     * @param array<mixed> $args
     */
    public function __call(string $method, array $args): string
    {
        return $method . ':' . implode(',', array_map(strval(...), $args));
    }

    public function declared(): string
    {
        return 'declared';
    }

    private function hidden(): string
    {
        return 'hidden';
    }
}

/**
 * @internal
 */
final class PlainRoot
{
    private function hidden(): string
    {
        return 'hidden';
    }
}
