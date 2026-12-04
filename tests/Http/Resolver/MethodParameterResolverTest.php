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

use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * Symfony's argument resolver over the framework's value resolver list: the
 * resolvers answer in priority order, a resolver that declines yields to the
 * next one, then the default value or null for a nullable type, otherwise it
 * fails loudly.
 *
 * @internal
 */
#[CoversNothing]
final class MethodParameterResolverTest extends TestCase
{
    #[Test]
    public function resolvesEveryArgumentInDeclarationOrder(): void
    {
        $harness = $this->harness([['name', 'Ada'], ['count', 7]]);

        $this->assertSame(['Ada', 7], $this->arguments($harness, 'handle'));
    }

    #[Test]
    public function laterResolverWinsWhenEarlierOnesDecline(): void
    {
        $harness = $this->harness([['nonexistent', 'never'], ['name', 'Ada'], ['count', 9]]);

        $this->assertSame(['Ada', 9], $this->arguments($harness, 'handle'));
    }

    #[Test]
    public function fallsBackToTheParameterDefaultWhenNoResolverSupportsIt(): void
    {
        // Only $name is resolved; $count (default 3) is filled from its default.
        $harness = $this->harness([['name', 'Ada']]);

        $this->assertSame(['Ada', 3], $this->arguments($harness, 'handle'));
    }

    #[Test]
    public function fallsBackToNullForATypedNullableParameterWhenNoResolverSupportsIt(): void
    {
        $this->assertSame([null], $this->arguments($this->harness([]), 'optional'));
    }

    #[Test]
    public function throwsWhenAnArgumentHasNeitherResolverNorDefault(): void
    {
        $harness = $this->harness([]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Could not resolve argument \$required of "[^"]+::needsunresolvable\(\)"/');

        $this->arguments($harness, 'needsUnresolvable');
    }

    #[Test]
    public function returnsAnEmptyListForAParameterlessMethod(): void
    {
        $this->assertSame([], $this->arguments($this->harness([['x', 1]]), 'noArgs'));
    }

    #[Test]
    public function forwardsRouteParametersToTheResolver(): void
    {
        $harness = $this->harness([['name', 'Ada']]);
        $recorder = $harness->container->get('test.recorder');
        $this->assertInstanceOf(MethodParameterRecorder::class, $recorder);

        $this->arguments($harness, 'handle', ['id' => 5]);

        $this->assertSame(['id' => 5], $recorder->seen);
    }

    #[Test]
    public function repeatedCallsGiveTheSameArguments(): void
    {
        $harness = $this->harness([['name', 'Ada'], ['count', 1]]);

        $first = $this->arguments($harness, 'handle');
        $second = $this->arguments($harness, 'handle');

        $this->assertSame($first, $second);
    }

    /**
     * @param list<array{string, mixed}> $resolvers parameter name and the value the resolver gives it, in registration order
     */
    private function harness(array $resolvers): ResolverHarness
    {
        return ResolverHarness::build(static function (ContainerBuilder $container) use ($resolvers): void {
            foreach ($resolvers as $index => [$name, $value]) {
                // Same priority: registration order decides, so a later one wins only when an earlier one declines.
                $container->register('test.resolver.' . $index, MethodParameterNamedResolver::class)
                    ->setArguments([$name, $value])
                    ->setAutoconfigured(true);
            }

            $container->register('test.recorder', MethodParameterRecorder::class)->setPublic(true)->setAutoconfigured(true);
            $container->register(MethodParameterResolverController::class, MethodParameterResolverController::class)->setAutoconfigured(true);
        });
    }

    /**
     * @param array<string, mixed> $route
     *
     * @return list<mixed>
     */
    private function arguments(ResolverHarness $harness, string $method, array $route = []): array
    {
        $request = new Request(attributes: ['_controller' => MethodParameterResolverController::class . '::' . $method] + $route);

        return $harness->argumentResolver()->getArguments($request, [new MethodParameterResolverController(), $method]);
    }
}

final readonly class MethodParameterNamedResolver implements ValueResolverInterface
{
    public function __construct(
        private string $parameterName,
        private mixed $value,
    ) {}

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return $argument->getName() === $this->parameterName ? [$this->value] : [];
    }
}

final class MethodParameterRecorder implements ValueResolverInterface
{
    /** @var array<string, mixed> */
    public array $seen = [];

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        $this->seen = array_intersect_key($request->attributes->all(), ['id' => true]);

        return [];
    }
}

#[AsController]
final class MethodParameterResolverController
{
    /** @return array<int, mixed> */
    public function handle(string $name, int $count = 3): array
    {
        return [$name, $count];
    }

    public function noArgs(): void {}

    public function needsUnresolvable(string $required): void {}

    public function optional(?string $maybe): void {}
}
