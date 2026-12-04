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

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\FacadeSwapRegistry;
use Middag\Framework\Tests\Kernel\Facade\Fixture\FakeGreeter;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterFacade;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterInterface;
use Middag\Framework\Tests\Kernel\Facade\Fixture\RealGreeter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The swap pass: user decorators, compile errors, the registry rules and the
 * consumers it does not reach.
 *
 * @internal
 */
#[CoversClass(FacadeSwapPass::class)]
#[CoversClass(FacadeSwapRegistry::class)]
final class FacadeSwapPassTest extends TestCase
{
    protected function tearDown(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
    }

    #[Test]
    public function aUserDecoratorStillAppliesAndTheSwapWinsOverIt(): void
    {
        foreach ([false, true] as $dumped) {
            $container = $this->withUserDecorator($dumped);
            AbstractFacade::setFacadeContainer($container);

            $decorated = $container->get(GreeterInterface::class);
            self::assertInstanceOf(LoudGreeter::class, $decorated);
            self::assertSame('REAL', $decorated->greet());

            $fake = new FakeGreeter();
            GreeterFacade::swap($fake);
            self::assertSame($fake, $container->get(GreeterInterface::class));

            GreeterFacade::clearResolvedInstance();
            self::assertInstanceOf(LoudGreeter::class, $container->get(GreeterInterface::class));
        }
    }

    #[Test]
    public function anAccessorThatNamesNoServiceFailsTheCompile(): void
    {
        $container = new ContainerBuilder();
        FacadeSwapPass::register($container, [GreeterFacade::class]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The facade accessor "' . GreeterInterface::class . '" names no service');
        $container->compile();
    }

    #[Test]
    public function theRegistryRefusesAnUnregisteredAccessorAndAWrongType(): void
    {
        $registry = new FacadeSwapRegistry([GreeterInterface::class => GreeterInterface::class]);

        try {
            $registry->swap('other.id', new FakeGreeter());
            self::fail('an unregistered accessor was accepted');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('not a registered accessor', $logicException->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $registry->swap(GreeterInterface::class, new stdClass());
    }

    #[Test]
    public function aConsumerCollectedByTagIsNotReachedByASwap(): void
    {
        $container = new ContainerBuilder();
        $container->register(GreeterInterface::class, RealGreeter::class)->addTag('app.greeter');
        $container->register('greeters', TaggedGreeters::class)
            ->setPublic(true)
            ->setArguments([new TaggedIteratorArgument('app.greeter')]);
        FacadeSwapPass::register($container, [GreeterFacade::class]);
        $container->compile();
        AbstractFacade::setFacadeContainer($container);

        GreeterFacade::swap(new FakeGreeter());

        $greeters = $container->get('greeters');
        self::assertInstanceOf(TaggedGreeters::class, $greeters);
        self::assertSame(['real'], $greeters->greetings());
    }

    private function withUserDecorator(bool $dumped): Container
    {
        $builder = new ContainerBuilder();
        $builder->register(GreeterInterface::class, RealGreeter::class);
        $builder->register(LoudGreeter::class, LoudGreeter::class)
            ->setDecoratedService(GreeterInterface::class)
            ->setArguments([new Reference('.inner')]);
        FacadeSwapPass::register($builder, [GreeterFacade::class]);
        $builder->compile();

        if (!$dumped) {
            return $builder;
        }

        $class = 'MiddagSwapDecorator' . bin2hex(random_bytes(6));
        $code = (new PhpDumper($builder))->dump(['class' => $class]);
        self::assertIsString($code);
        eval('?>' . $code);
        $container = new $class();
        self::assertInstanceOf(Container::class, $container);

        return $container;
    }
}

/**
 * @internal
 */
final readonly class LoudGreeter implements GreeterInterface
{
    public function __construct(
        private GreeterInterface $inner,
    ) {}

    public function greet(): string
    {
        return strtoupper($this->inner->greet());
    }
}

/**
 * @internal
 */
final readonly class TaggedGreeters
{
    /**
     * @param iterable<GreeterInterface> $greeters
     */
    public function __construct(
        private iterable $greeters,
    ) {}

    /**
     * @return list<string>
     */
    public function greetings(): array
    {
        $out = [];

        foreach ($this->greeters as $greeter) {
            $out[] = $greeter->greet();
        }

        return $out;
    }
}
