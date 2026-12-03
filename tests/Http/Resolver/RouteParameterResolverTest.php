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

use Middag\Framework\Http\Resolver\RouteParameterResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Fallback resolver for route scalars: claims untyped and builtin parameters,
 * coerces by the declared scalar type as Symfony's RequestAttributeValueResolver
 * does (404 when the value cannot be coerced), and falls back to defaults.
 *
 * @internal
 */
#[CoversClass(RouteParameterResolver::class)]
final class RouteParameterResolverTest extends TestCase
{
    #[Test]
    public function supportsAnUntypedParameter(): void
    {
        $this->assertTrue((new RouteParameterResolver())->supports($this->param('scalars', 'untyped')));
    }

    #[Test]
    public function supportsABuiltinScalarParameter(): void
    {
        $this->assertTrue((new RouteParameterResolver())->supports($this->param('scalars', 'id')));
    }

    #[Test]
    public function doesNotSupportAnObjectParameter(): void
    {
        $this->assertFalse((new RouteParameterResolver())->supports($this->param('service', 'svc')));
    }

    #[Test]
    public function doesNotSupportAUnionTypeParameter(): void
    {
        $this->assertFalse((new RouteParameterResolver())->supports($this->param('withUnion', 'mixed')));
    }

    #[Test]
    public function castsMatchedRouteValuesToTheDeclaredScalarType(): void
    {
        $resolver = new RouteParameterResolver();

        $this->assertSame(42, $resolver->resolve($this->param('scalars', 'id'), ['id' => '42']));
        $this->assertTrue($resolver->resolve($this->param('scalars', 'active'), ['active' => '1']));
        $this->assertFalse($resolver->resolve($this->param('scalars', 'active'), ['active' => '0']));
        $this->assertSame(3.5, $resolver->resolve($this->param('scalars', 'ratio'), ['ratio' => '3.5']));
        $this->assertSame('hello', $resolver->resolve($this->param('scalars', 'slug'), ['slug' => 'hello']));
    }

    #[Test]
    public function coercesValuesAsPhpWouldPassThemToTheTypedArgument(): void
    {
        $resolver = new RouteParameterResolver();

        $this->assertSame(6, $resolver->resolve($this->param('scalars', 'id'), ['id' => '06']));
        $this->assertSame(-3, $resolver->resolve($this->param('scalars', 'id'), ['id' => '-3']));
        $this->assertSame(1000, $resolver->resolve($this->param('scalars', 'id'), ['id' => '1e3']));
        $this->assertSame(7, $resolver->resolve($this->param('scalars', 'id'), ['id' => 7]));
        $this->assertSame(2.0, $resolver->resolve($this->param('scalars', 'ratio'), ['ratio' => '2']));
        $this->assertTrue($resolver->resolve($this->param('scalars', 'active'), ['active' => 'yes']));
        $this->assertFalse($resolver->resolve($this->param('scalars', 'active'), ['active' => 'off']));
        $this->assertSame('5', $resolver->resolve($this->param('scalars', 'slug'), ['slug' => 5]));
    }

    #[Test]
    #[DataProvider('uncoercibleValues')]
    public function aValueThatCannotBeCoercedIsNotFound(string $method, string $name, mixed $value): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage(sprintf('The value for the "%s" route parameter is invalid.', $name));

        (new RouteParameterResolver())->resolve($this->param($method, $name), [$name => $value]);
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
        $this->assertNull((new RouteParameterResolver())->resolve($this->param('nullable', 'id'), ['id' => null]));
    }

    #[Test]
    public function returnsUntypedRouteValuesVerbatim(): void
    {
        $resolver = new RouteParameterResolver();

        $this->assertSame('raw', $resolver->resolve($this->param('scalars', 'untyped'), ['untyped' => 'raw']));
    }

    #[Test]
    public function returnsUnionTypedRouteValuesVerbatim(): void
    {
        $resolver = new RouteParameterResolver();

        // A non-named (union) type skips the scalar-cast match arm entirely.
        $this->assertSame('7', $resolver->resolve($this->param('withUnion', 'mixed'), ['mixed' => '7']));
    }

    #[Test]
    public function fallsBackToTheDefaultWhenTheRouteValueIsMissing(): void
    {
        $resolver = new RouteParameterResolver();

        $this->assertSame(1, $resolver->resolve($this->param('withDefault', 'page'), []));
    }

    #[Test]
    public function throwsWhenTheRouteValueIsMissingAndNoDefaultExists(): void
    {
        $resolver = new RouteParameterResolver();

        $this->expectException(RuntimeException::class);

        $resolver->resolve($this->param('scalars', 'id'), []);
    }

    private function param(string $method, string $name): ReflectionParameter
    {
        foreach ((new ReflectionMethod(RouteParameterResolverController::class, $method))->getParameters() as $param) {
            if ($param->getName() === $name) {
                return $param;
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
