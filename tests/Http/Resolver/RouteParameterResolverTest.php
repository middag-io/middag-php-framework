<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Resolver;

use Middag\Framework\Http\ArgumentResolver\RouteScalarValueResolver;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Route scalars: the value resolver reads the request attributes, coerces by
 * the declared scalar type as Symfony 8.1's attribute resolver does (404 when
 * the value cannot be coerced), and leaves a missing value to the default
 * value resolver of the chain.
 *
 * @internal
 */
#[CoversClass(RouteScalarValueResolver::class)]
final class RouteParameterResolverTest extends TestCase
{
    #[Test]
    public function supportsAnUntypedParameter(): void
    {
        $this->assertNotSame([], $this->resolve('scalars', 'untyped', ['untyped' => 'raw']));
    }

    #[Test]
    public function supportsABuiltinScalarParameter(): void
    {
        $this->assertNotSame([], $this->resolve('scalars', 'id', ['id' => '42']));
    }

    #[Test]
    public function doesNotSupportAnObjectParameter(): void
    {
        // A service argument carries no route value: the resolver yields
        // nothing and the service value resolver of the chain takes it.
        $this->assertSame([], $this->resolve('service', 'svc', []));
    }

    #[Test]
    public function doesNotSupportAUnionTypeParameter(): void
    {
        // A union is never coerced: without a route value there is nothing to
        // yield (the default or the service resolver decides), with one the
        // raw value passes through.
        $this->assertSame([], $this->resolve('withUnion', 'mixed', []));
    }

    #[Test]
    public function castsMatchedRouteValuesToTheDeclaredScalarType(): void
    {
        $this->assertSame(42, $this->value('scalars', 'id', '42'));
        $this->assertTrue($this->value('scalars', 'active', '1'));
        $this->assertFalse($this->value('scalars', 'active', '0'));
        $this->assertSame(3.5, $this->value('scalars', 'ratio', '3.5'));
        $this->assertSame('hello', $this->value('scalars', 'slug', 'hello'));
    }

    #[Test]
    public function coercesValuesAsPhpWouldPassThemToTheTypedArgument(): void
    {
        $this->assertSame(6, $this->value('scalars', 'id', '06'));
        $this->assertSame(-3, $this->value('scalars', 'id', '-3'));
        $this->assertSame(1000, $this->value('scalars', 'id', '1e3'));
        $this->assertSame(7, $this->value('scalars', 'id', 7));
        $this->assertSame(2.0, $this->value('scalars', 'ratio', '2'));
        $this->assertTrue($this->value('scalars', 'active', 'yes'));
        $this->assertFalse($this->value('scalars', 'active', 'off'));
        $this->assertSame('5', $this->value('scalars', 'slug', 5));
    }

    #[Test]
    #[DataProvider('uncoercibleValues')]
    public function aValueThatCannotBeCoercedIsNotFound(string $method, string $name, mixed $value): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage(sprintf('The value for the "%s" route parameter is invalid.', $name));

        $this->resolve($method, $name, [$name => $value]);
    }

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function uncoercibleValues(): iterable
    {
        yield 'int from letters' => ['scalars', 'id', 'abc'];

        yield 'int from a fraction' => ['scalars', 'id', '1.5'];

        yield 'int overflow' => ['scalars', 'id', '99999999999999999999'];

        yield 'int from empty' => ['scalars', 'id', ''];

        yield 'int from null' => ['scalars', 'id', null];

        yield 'float from letters' => ['scalars', 'ratio', 'abc'];

        yield 'bool from a word' => ['scalars', 'active', 'maybe'];

        yield 'string from an array' => ['scalars', 'slug', ['a']];
    }

    #[Test]
    public function aNullValueReachesANullableParameter(): void
    {
        $this->assertNull($this->value('nullable', 'id', null));
    }

    #[Test]
    public function returnsUntypedRouteValuesVerbatim(): void
    {
        $this->assertSame('raw', $this->value('scalars', 'untyped', 'raw'));
    }

    #[Test]
    public function returnsUnionTypedRouteValuesVerbatim(): void
    {
        // A non-named (union) type skips the scalar-cast match arm entirely.
        $this->assertSame('7', $this->value('withUnion', 'mixed', '7'));
    }

    #[Test]
    public function fallsBackToTheDefaultWhenTheRouteValueIsMissing(): void
    {
        // The default comes from the default value resolver of the chain.
        $arguments = ResolverHarness::build()->argumentResolver()->getArguments(new Request(), [new RouteParameterResolverController(), 'withDefault']);

        $this->assertSame([1], $arguments);
    }

    #[Test]
    public function throwsWhenTheRouteValueIsMissingAndNoDefaultExists(): void
    {
        $this->expectException(RuntimeException::class);

        ResolverHarness::build()->argumentResolver()->getArguments(new Request(), [new RouteParameterResolverController(), 'scalars']);
    }

    private function value(string $method, string $name, mixed $raw): mixed
    {
        $resolved = $this->resolve($method, $name, [$name => $raw]);

        $this->assertCount(1, $resolved);

        return $resolved[0];
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @return list<mixed>
     */
    private function resolve(string $method, string $name, array $attributes): array
    {
        return (new RouteScalarValueResolver())->resolve(new Request(attributes: $attributes), $this->argument($method, $name));
    }

    private function argument(string $method, string $name): ArgumentMetadata
    {
        foreach ((new ArgumentMetadataFactory())->createArgumentMetadata([new RouteParameterResolverController(), $method]) as $argument) {
            if ($argument->getName() === $name) {
                return $argument;
            }
        }

        throw new RuntimeException('parameter not found: ' . $name);
    }
}

final class RouteParameterResolverService {}

final class RouteParameterResolverController
{
    public function scalars(int $id, bool $active, float $ratio, string $slug, $untyped): void {}

    public function withUnion(int|string $mixed): void {}

    public function withDefault(int $page = 1): void {}

    public function nullable(?int $id): void {}

    public function service(RouteParameterResolverService $svc): void {}
}
