<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver;

use Countable;
use Middag\Framework\Http\ArgumentResolver\RouteScalarValueResolver;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Stringable;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Route values: the body is Symfony 8.1's `RequestAttributeValueResolver`, so
 * both supported lines answer 404 for a value that cannot become the declared
 * scalar type (7.4 would raise a TypeError, a 500).
 *
 * @internal
 */
#[CoversClass(RouteScalarValueResolver::class)]
final class RouteScalarValueResolverTest extends TestCase
{
    #[Test]
    #[DataProvider('coerced')]
    public function coercesLikePhpWould(string $type, mixed $raw, mixed $expected): void
    {
        $resolved = $this->resolve($type, $raw);

        self::assertSame([$expected], $resolved);
    }

    /**
     * @return iterable<string, array{string, mixed, mixed}>
     */
    public static function coerced(): iterable
    {
        yield 'zero padded int' => ['int', '06', 6];

        yield 'int' => ['int', '42', 42];

        yield 'negative int' => ['int', '-3', -3];

        yield 'integral exponent int' => ['int', '1e3', 1000];

        yield 'float' => ['float', '1.5', 1.5];

        yield 'int as float' => ['float', '2', 2.0];

        yield 'string' => ['string', 'abc', 'abc'];

        yield 'numeric string' => ['string', 12, '12'];

        yield 'bool true' => ['bool', '1', true];

        yield 'bool false' => ['bool', 'false', false];

        yield 'bool on' => ['bool', 'on', true];

        yield 'union type raw' => ['int|string', 'x', 'x'];

        yield 'intersection type raw' => [Stringable::class . '&' . Countable::class, 'x', 'x'];
    }

    #[Test]
    #[DataProvider('notFound')]
    public function answers404ForAValueThatCannotBeCoerced(string $type, mixed $raw): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('The value for the "id" route parameter is invalid.');

        $this->resolve($type, $raw);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function notFound(): iterable
    {
        yield 'letters for int' => ['int', 'abc'];

        yield 'overflowing int' => ['int', '99999999999999999999'];

        yield 'letters for float' => ['float', 'abc'];

        yield 'maybe for bool' => ['bool', 'maybe'];

        yield 'array for string' => ['string', ['a']];

        yield 'array for bool' => ['bool', ['a']];
    }

    #[Test]
    public function aFractionalValueForAnIntIsTruncatedWithADeprecationLikeSymfony(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = [$level, $message];

            return true;
        });

        try {
            $resolved = $this->resolve('int', '1.5');
        } finally {
            restore_error_handler();
        }

        self::assertSame([1], $resolved);
        self::assertCount(1, $deprecations);
        self::assertSame(E_DEPRECATED, $deprecations[0][0]);
        self::assertStringContainsString('loses precision', $deprecations[0][1]);
    }

    #[Test]
    public function nullReachesANullableArgument(): void
    {
        self::assertSame([null], (new RouteScalarValueResolver())->resolve(
            new Request(attributes: ['id' => null]),
            new ArgumentMetadata('id', 'int', false, false, null, true),
        ));
    }

    #[Test]
    public function aNameThatIsNotARequestAttributeResolvesToNothing(): void
    {
        self::assertSame([], (new RouteScalarValueResolver())->resolve(
            new Request(attributes: ['other' => '1']),
            new ArgumentMetadata('id', 'int', false, false, null),
        ));
    }

    #[Test]
    public function aVariadicArgumentResolvesToNothing(): void
    {
        self::assertSame([], (new RouteScalarValueResolver())->resolve(
            new Request(attributes: ['id' => '1']),
            new ArgumentMetadata('id', 'int', true, false, null),
        ));
    }

    #[Test]
    public function anUntypedArgumentGetsTheRawValue(): void
    {
        self::assertSame(['7'], (new RouteScalarValueResolver())->resolve(
            new Request(attributes: ['id' => '7']),
            new ArgumentMetadata('id', null, false, false, null),
        ));
    }

    #[Test]
    public function aStringableIsAcceptedForAString(): void
    {
        $value = new class implements Stringable {
            public function __toString(): string
            {
                return 'from-stringable';
            }
        };

        self::assertSame(['from-stringable'], $this->resolve('string', $value));
    }

    #[Test]
    public function throughTheKernelAnInvalidRouteIntegerIsA404AndTheActionNeverRuns(): void
    {
        $harness = ResolverHarness::build(self::registerProbe(...));

        try {
            $harness->handle(new Request(), ProbeController::class . '::route', ['id' => 'abc']);
            self::fail('A 404 was expected.');
        } catch (NotFoundHttpException) {
            $probe = $harness->container->get(ProbeController::class);
            self::assertInstanceOf(ProbeController::class, $probe);
            self::assertSame([], $probe->received);
        }
    }

    #[Test]
    public function throughTheKernelAZeroPaddedRouteIntegerReachesTheActionAsAnInt(): void
    {
        $harness = ResolverHarness::build(self::registerProbe(...));

        $harness->handle(new Request(), ProbeController::class . '::route', ['id' => '06']);

        $probe = $harness->container->get(ProbeController::class);
        self::assertInstanceOf(ProbeController::class, $probe);
        self::assertSame([6], $probe->received);
    }

    #[Test]
    public function throughTheKernelNullReachesANullableRouteArgument(): void
    {
        $harness = ResolverHarness::build(self::registerProbe(...));

        $harness->handle(new Request(), ProbeController::class . '::optional', ['id' => null]);

        $probe = $harness->container->get(ProbeController::class);
        self::assertInstanceOf(ProbeController::class, $probe);
        self::assertSame([null], $probe->received);
    }

    public static function registerProbe(ContainerBuilder $container): void
    {
        $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
    }

    /**
     * @return list<mixed>
     */
    private function resolve(string $type, mixed $raw): array
    {
        return (new RouteScalarValueResolver())->resolve(
            new Request(attributes: ['id' => $raw]),
            new ArgumentMetadata('id', $type, false, false, null),
        );
    }
}
