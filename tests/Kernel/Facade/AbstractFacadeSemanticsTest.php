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
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\FacadeSwapRegistry;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Kernel\Facade\Fixture\FakeGreeter;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterFacade;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterInterface;
use Middag\Framework\Tests\Kernel\Facade\Fixture\RealGreeter;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\DependencyInjection\ResettableServicePass;
use Symfony\Component\HttpKernel\DependencyInjection\ServicesResetter;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Facade semantics, as Laravel's `Illuminate\Support\Facades\Facade::swap()`:
 * the swap reaches the facade and every later resolution of the accessor in
 * the container, an object built before it keeps what it received, and the
 * clear restores the accessor, not the consumers built meanwhile.
 *
 * @internal
 */
#[CoversClass(AbstractFacade::class)]
#[CoversClass(FacadeSwapPass::class)]
#[CoversClass(FacadeSwapRegistry::class)]
final class AbstractFacadeSemanticsTest extends TestCase
{
    protected function setUp(): void
    {
        $this->resetFacades();
    }

    protected function tearDown(): void
    {
        $this->resetFacades();
    }

    #[Test]
    public function withoutASwapTheAccessorIsTheSameSharedService(): void
    {
        $container = $this->container();
        $original = $container->get(GreeterInterface::class);

        self::assertInstanceOf(RealGreeter::class, $original);
        self::assertSame($original, $container->get(GreeterInterface::class));
        self::assertSame($original, GreeterFacade::getFacadeRoot());
    }

    #[Test]
    public function aSwapReachesTheFacadeAndTheAccessById(): void
    {
        $container = $this->container();
        $fake = new FakeGreeter();

        GreeterFacade::swap($fake);

        self::assertSame($fake, GreeterFacade::getFacadeRoot());
        self::assertSame($fake, $container->get(GreeterInterface::class));
        self::assertSame('fake', GreeterFacade::greet());
    }

    #[Test]
    public function aServiceBuiltBeforeTheSwapKeepsTheOriginal(): void
    {
        $container = $this->container();
        $consumer = $container->get(GreeterConsumer::class);
        self::assertInstanceOf(GreeterConsumer::class, $consumer);

        GreeterFacade::swap(new FakeGreeter());

        self::assertInstanceOf(RealGreeter::class, $consumer->greeter);
    }

    #[Test]
    public function aServiceBuiltAfterTheSwapReceivesTheFake(): void
    {
        $container = $this->container();
        $fake = new FakeGreeter();
        GreeterFacade::swap($fake);

        $consumer = $container->get(GreeterConsumer::class);
        self::assertInstanceOf(GreeterConsumer::class, $consumer);

        self::assertSame($fake, $consumer->greeter);
    }

    #[Test]
    public function aSharedServiceBuiltDuringTheSwapKeepsTheFakeAfterTheClear(): void
    {
        $container = $this->container();
        $fake = new FakeGreeter();
        GreeterFacade::swap($fake);
        $consumer = $container->get(GreeterConsumer::class);

        GreeterFacade::clearResolvedInstance();

        self::assertInstanceOf(GreeterConsumer::class, $consumer);
        self::assertSame($fake, $consumer->greeter);
        self::assertSame($consumer, $container->get(GreeterConsumer::class));
        self::assertInstanceOf(RealGreeter::class, $container->get(GreeterInterface::class));
    }

    #[Test]
    public function theClearRestoresTheOriginalForTheFacadeAndTheAccessById(): void
    {
        $container = $this->container();
        $original = $container->get(GreeterInterface::class);

        GreeterFacade::swap(new FakeGreeter());
        GreeterFacade::clearResolvedInstance();

        self::assertSame($original, GreeterFacade::getFacadeRoot());
        self::assertSame($original, $container->get(GreeterInterface::class));
    }

    #[Test]
    public function clearResolvedInstancesRestoresEverySwapOfTheSlot(): void
    {
        $container = $this->container();
        $original = $container->get(GreeterInterface::class);

        GreeterFacade::swap(new FakeGreeter());
        AbstractFacade::clearResolvedInstances();

        self::assertSame($original, $container->get(GreeterInterface::class));
        self::assertSame($original, GreeterFacade::getFacadeRoot());
    }

    #[Test]
    public function anAccessorThatIsAnAliasIsSwappedByItsId(): void
    {
        $container = new ContainerBuilder();
        $container->register(RealGreeter::class, RealGreeter::class)->setPublic(true);
        $container->setAlias('greeter', RealGreeter::class);
        FacadeSwapPass::register($container, [AliasGreeterFacade::class]);
        $container->compile();
        AbstractFacade::setFacadeContainer($container);

        $fake = new FakeGreeter();
        AliasGreeterFacade::swap($fake);

        self::assertSame($fake, $container->get('greeter'));
        // Another id of the same service is not reached, as in Laravel.
        self::assertInstanceOf(RealGreeter::class, $container->get(RealGreeter::class));
    }

    #[Test]
    public function aTaggedDefinitionIsASwappableAccessor(): void
    {
        $container = new ContainerBuilder();
        $container->register(GreeterInterface::class, RealGreeter::class)->addTag(FacadeSwapPass::TAG);
        FacadeSwapPass::register($container);
        $container->compile();
        AbstractFacade::setFacadeContainer($container);

        $fake = new FakeGreeter();
        GreeterFacade::swap($fake);

        self::assertSame($fake, $container->get(GreeterInterface::class));
    }

    /**
     * An action argument typed with the accessor is resolved by Symfony's
     * `ServiceValueResolver` through the controller's argument locator. There is
     * no value resolver of the framework's own: the decorator that
     * `FacadeSwapPass` puts on the accessor is what the locator reaches, so the
     * swap arrives at the action and a service built before it keeps the
     * original, as everywhere else.
     */
    #[Test]
    public function actionArgument(): void
    {
        $harness = KernelHarness::create()
            ->controller(GreeterActionController::class)
            ->route('greet', '/greet', [GreeterActionController::class, 'greet'], ['GET'])
            ->build(static function (ContainerBuilder $container): void {
                $container->register(GreeterInterface::class, RealGreeter::class)->addTag(FacadeSwapPass::TAG);
            });
        AbstractFacade::setFacadeContainer($harness->container());

        $request = static fn (): ServerRequest => (new ServerRequest('GET', '/greet'))->withHeader('Accept', 'application/json');

        $before = $harness->handle($request());
        self::assertSame('real', json_decode((string) $before->getBody(), true, 512, JSON_THROW_ON_ERROR)['greeting']);

        $fake = new FakeGreeter();
        GreeterFacade::swap($fake);

        $after = $harness->handle($request());
        self::assertSame('fake', json_decode((string) $after->getBody(), true, 512, JSON_THROW_ON_ERROR)['greeting']);
        self::assertSame($fake, $harness->container()->get(GreeterInterface::class));

        GreeterFacade::clearResolvedInstance();

        $restored = $harness->handle($request());
        self::assertSame('real', json_decode((string) $restored->getBody(), true, 512, JSON_THROW_ON_ERROR)['greeting']);
    }

    #[Test]
    public function aSwapOfAnAccessorThatIsNotRegisteredIsRefused(): void
    {
        $container = new ContainerBuilder();
        $container->register(GreeterInterface::class, RealGreeter::class)->setPublic(true);
        FacadeSwapPass::register($container);
        $container->compile();
        AbstractFacade::setFacadeContainer($container);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is not a registered accessor');
        GreeterFacade::swap(new FakeGreeter());
    }

    #[Test]
    public function aSwapWithAnInstanceOfAnotherTypeIsRefused(): void
    {
        $this->container();

        $this->expectException(InvalidArgumentException::class);
        GreeterFacade::swap(new stdClass());
    }

    #[Test]
    public function aSyntheticAccessorIsRefusedAtCompile(): void
    {
        $container = new ContainerBuilder();
        $container->register(GreeterInterface::class)->setSynthetic(true)->setPublic(true);
        FacadeSwapPass::register($container, [GreeterFacade::class]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The facade accessor "' . GreeterInterface::class . '" is a synthetic service');
        $container->compile();
    }

    #[Test]
    public function aContainerResetWithTheSlotClearRestoresTheOriginalEverywhere(): void
    {
        $container = $this->container();
        GreeterFacade::swap(new FakeGreeter());

        $container->reset();
        AbstractFacade::clearResolvedInstances();

        self::assertInstanceOf(RealGreeter::class, $container->get(GreeterInterface::class));
        self::assertInstanceOf(RealGreeter::class, GreeterFacade::getFacadeRoot());
    }

    #[Test]
    public function theRealDefinitionOfAnAccessorKeepsItsTags(): void
    {
        $container = new ContainerBuilder();
        $container->register(GreeterInterface::class, RealGreeter::class)->addTag('kernel.reset', ['method' => 'reset']);
        FacadeSwapPass::register($container, [GreeterFacade::class]);
        $container->compile();

        self::assertTrue($container->hasDefinition(FacadeSwapPass::INNER_PREFIX . GreeterInterface::class));
        self::assertTrue($container->getDefinition(FacadeSwapPass::INNER_PREFIX . GreeterInterface::class)->hasTag('kernel.reset'));
    }

    #[Test]
    public function theServicesResetterResetsTheRealServiceOfAnAccessor(): void
    {
        $container = new ContainerBuilder();
        $container->register(GreeterInterface::class, RealGreeter::class)
            ->setPublic(true)
            ->addTag('kernel.reset', ['method' => 'reset']);
        // The services resetter lives in the DependencyInjection component from Symfony 8.1, in HttpKernel on 7.4.
        $resetter = class_exists(\Symfony\Component\DependencyInjection\ServicesResetter::class)
            ? \Symfony\Component\DependencyInjection\ServicesResetter::class
            : ServicesResetter::class;
        $container->register('services_resetter', $resetter)->setArguments([null, []]);
        $container->register(Resets::class, Resets::class)
            ->setPublic(true)
            ->setArguments([new Reference('services_resetter')]);
        FacadeSwapPass::register($container, [GreeterFacade::class]);
        // The pass lives in the DependencyInjection component from Symfony 8.1, in HttpKernel on 7.4.
        $resettable = class_exists(\Symfony\Component\DependencyInjection\Compiler\ResettableServicePass::class)
            ? \Symfony\Component\DependencyInjection\Compiler\ResettableServicePass::class
            : ResettableServicePass::class;
        $container->addCompilerPass(new $resettable(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -32);
        $container->compile();

        $real = $container->get(GreeterInterface::class);
        self::assertInstanceOf(RealGreeter::class, $real);
        $resets = $container->get(Resets::class);
        self::assertInstanceOf(Resets::class, $resets);

        $resets->resetter->reset();

        self::assertSame(1, $real->resets);
    }

    #[Test]
    public function aFacadeThatIsNotCachedResolvesOnEveryCall(): void
    {
        $container = $this->countingContainer();
        AbstractFacade::setFacadeContainer($container);

        self::assertNotSame(UncachedFacade::getFacadeRoot(), UncachedFacade::getFacadeRoot());
        self::assertSame(2, $container->gets);
    }

    #[Test]
    public function aCachedFacadeResolvesOnce(): void
    {
        $container = $this->countingContainer();
        AbstractFacade::setFacadeContainer($container);

        self::assertSame(SemanticsFacade::getFacadeRoot(), SemanticsFacade::getFacadeRoot());
        self::assertSame(1, $container->gets);
    }

    #[Test]
    public function withoutAContainerASwapOnlyFillsTheFacade(): void
    {
        $fake = new stdClass();
        SemanticsFacade::swap($fake);

        self::assertSame($fake, SemanticsFacade::getFacadeRoot());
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

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(GreeterInterface::class, RealGreeter::class);
        $container->register(GreeterConsumer::class, GreeterConsumer::class)
            ->setPublic(true)
            ->setArguments([new Reference(GreeterInterface::class)]);
        FacadeSwapPass::register($container, [GreeterFacade::class]);
        $container->compile();
        AbstractFacade::setFacadeContainer($container);

        return $container;
    }

    private function resetFacades(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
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
final readonly class GreeterConsumer
{
    public function __construct(
        public GreeterInterface $greeter,
    ) {}
}

/**
 * @internal
 */
final readonly class Resets
{
    public function __construct(
        public ResetInterface $resetter,
    ) {}
}

/**
 * @internal
 */
final class AliasGreeterFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): string
    {
        return 'greeter';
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
final class UncachedFacade extends AbstractFacade
{
    protected static bool $cached = false;

    public static function getFacadeAccessor(): string
    {
        return 'semantics.uncached';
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

/**
 * An action that asks for the accessor by type.
 *
 * @internal
 */
final class GreeterActionController
{
    public function greet(GreeterInterface $greeter): JsonResponse
    {
        return new JsonResponse(['greeting' => $greeter->greet()]);
    }
}
