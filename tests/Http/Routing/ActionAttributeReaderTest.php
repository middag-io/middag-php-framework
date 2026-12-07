<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Routing;

use Closure;
use LogicException;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\Routing\ActionAttributeReader;
use Middag\Framework\Tests\Http\Fixture\InnerMiddleware;
use Middag\Framework\Tests\Http\Fixture\MiddlewareController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The shapes `actionOf()` reads: the action the kernel is about to call, as
 * `[object-or-class, method]`, null for an anonymous closure, and a refusal for
 * a closure whose `#[Middleware]` would be silently ignored.
 *
 * @internal
 */
#[CoversClass(ActionAttributeReader::class)]
final class ActionAttributeReaderTest extends TestCase
{
    #[Test]
    public function anObjectMethodPairIsReadAsItIs(): void
    {
        $controller = new MiddlewareController();

        self::assertSame([$controller, 'run'], (new ActionAttributeReader())->actionOf([$controller, 'run']));
        self::assertSame([MiddlewareController::class, 'run'], (new ActionAttributeReader())->actionOf([MiddlewareController::class, 'run']));
    }

    #[Test]
    public function aClassMethodStringIsSplitIntoItsPair(): void
    {
        self::assertSame(
            [MiddlewareController::class, 'run'],
            (new ActionAttributeReader())->actionOf(MiddlewareController::class . '::run'),
        );
    }

    #[Test]
    #[DataProvider('incompleteStaticStrings')]
    public function aClassMethodStringWithAnEmptySideHasNoAction(string $controller): void
    {
        self::assertNull((new ActionAttributeReader())->actionOf($controller));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function incompleteStaticStrings(): iterable
    {
        yield 'no class' => ['::run'];

        yield 'no method' => [MiddlewareController::class . '::'];
    }

    #[Test]
    public function anInvokableObjectStandsForItsInvokeMethod(): void
    {
        $invokable = new ReaderInvokableAction();

        self::assertSame([$invokable, '__invoke'], (new ActionAttributeReader())->actionOf($invokable));
    }

    #[Test]
    public function aNamedClosureBoundToAControllerStandsForItsAction(): void
    {
        $controller = new ReaderController();

        self::assertSame([$controller, 'show'], (new ActionAttributeReader())->actionOf($controller->show(...)));
    }

    #[Test]
    public function aMagicCallClosureBoundToAControllerStandsForItsAction(): void
    {
        $controller = new ReaderController();

        self::assertSame([$controller, 'dynamic'], (new ActionAttributeReader())->actionOf($controller->dynamic(...)));
    }

    #[Test]
    public function theMiddlewareOfTheBoundActionIsReadThroughThePair(): void
    {
        $reader = new ActionAttributeReader();
        $action = $reader->actionOf((new ReaderController())->show(...));

        self::assertNotNull($action);
        self::assertSame([InnerMiddleware::class], $reader->middlewareIds($action[0], $action[1]));
    }

    #[Test]
    public function anAnonymousClosureHasNoAction(): void
    {
        self::assertNull((new ActionAttributeReader())->actionOf(static fn (): Response => new Response()));
    }

    #[Test]
    public function aClosureThatDeclaresMiddlewareIsRefused(): void
    {
        $closure = #[Middleware(InnerMiddleware::class)] static fn (): Response => new Response();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A closure handler declares #[Middleware]');

        (new ActionAttributeReader())->actionOf($closure);
    }

    /**
     * @param Closure(): Closure $closure
     */
    #[Test]
    #[DataProvider('staticControllerClosures')]
    public function aNamedClosureOfAControllerClassWithoutInstanceIsRefused(Closure $closure, string $action): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(sprintf('Closure of %s::%s() cannot be read for its #[Middleware]', ReaderController::class, $action));

        (new ActionAttributeReader())->actionOf($closure());
    }

    /**
     * @return iterable<string, array{Closure(): Closure, string}>
     */
    public static function staticControllerClosures(): iterable
    {
        yield 'static action' => [static fn (): Closure => ReaderController::listing(...), 'listing'];

        yield '__callStatic' => [static fn (): Closure => ReaderController::magicStatic(...), 'magicStatic'];
    }

    #[Test]
    public function aStaticActionThatDeclaresMiddlewareIsRefused(): void
    {
        // Its #[Middleware] would never be read: the closure has no instance.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('#[Middleware]');

        (new ActionAttributeReader())->actionOf(ReaderController::guardedListing(...));
    }

    #[Test]
    public function aValueThatIsNoCallableShapeHasNoAction(): void
    {
        $reader = new ActionAttributeReader();

        self::assertNull($reader->actionOf(42));
        self::assertNull($reader->actionOf(new ReaderPlainObject()));
        self::assertNull($reader->actionOf([new ReaderPlainObject()]));
    }
}

/**
 * @internal
 */
final class ReaderController implements ControllerInterface
{
    /**
     * @param list<mixed> $arguments
     */
    public function __call(string $name, array $arguments): Response
    {
        return new Response($name);
    }

    /**
     * @param list<mixed> $arguments
     */
    public static function __callStatic(string $name, array $arguments): Response
    {
        return new Response($name);
    }

    public function setContainer(ContainerInterface $container): ?ContainerInterface
    {
        return null;
    }

    public function setRequest(Request $request): void {}

    public function handle(): void {}

    #[Middleware(InnerMiddleware::class)]
    public function show(): Response
    {
        return new Response('show');
    }

    public static function listing(): Response
    {
        return new Response('listing');
    }

    #[Middleware(InnerMiddleware::class)]
    public static function guardedListing(): Response
    {
        return new Response('guarded');
    }
}

/**
 * @internal
 */
final class ReaderInvokableAction
{
    public function __invoke(): Response
    {
        return new Response('invoked');
    }
}

/**
 * @internal
 */
final class ReaderPlainObject {}
