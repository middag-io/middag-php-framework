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

use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\Greeter;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\ServiceValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * A component adds an argument resolver by implementing `ValueResolverInterface`
 * (autoconfigured to the tag `controller.argument_value_resolver`, priority 0)
 * or by an explicit tag with its own priority (FW-019). The chain is ordered by
 * priority, so a component decides whether it runs before or after the framework
 * resolver for the same class-typed argument.
 *
 * @internal
 */
#[CoversNothing]
final class ArgumentResolverExtensionTest extends TestCase
{
    #[Test]
    public function aResolverThatImplementsTheInterfaceIsAddedWithoutATag(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(TaggedGreeterResolver::class, TaggedGreeterResolver::class)->setAutoconfigured(true);
        });

        $arguments = $harness->argumentResolver()->getArguments(new Request(), static fn (Greeter $greeter): Response => new Response());

        self::assertSame(TaggedGreeterResolver::$greeter, $arguments[0]);
    }

    #[Test]
    public function aResolverAtThePriorityZeroRunsBeforeTheServiceResolver(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            // A Greeter service exists too: the ServiceValueResolver (-50) would give it.
            $container->register(Greeter::class, Greeter::class)->setPublic(true);
            $container->register(TaggedGreeterResolver::class, TaggedGreeterResolver::class)->addTag('controller.argument_value_resolver');
        });

        $arguments = $harness->argumentResolver()->getArguments(new Request(), static fn (Greeter $greeter): Response => new Response());

        self::assertSame(TaggedGreeterResolver::$greeter, $arguments[0], 'the component resolver won over the service');
    }

    #[Test]
    public function aLowerPriorityRunsAfterTheServiceResolver(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register('greeter.service', Greeter::class)->setPublic(true);
            $container->register(TaggedGreeterResolver::class, TaggedGreeterResolver::class)
                ->addTag('controller.argument_value_resolver', ['priority' => -60]);
        });

        $resolvers = array_map(static fn (object $resolver): string => $resolver::class, $this->resolvers($harness));

        $component = array_search(TaggedGreeterResolver::class, $resolvers, true);
        $service = array_search(ServiceValueResolver::class, $resolvers, true);

        self::assertIsInt($component);
        self::assertIsInt($service);
        self::assertGreaterThan($service, $component, 'priority -60 is below the service resolver (-50)');
    }

    #[Test]
    public function aHigherPriorityRunsBeforeTheFrameworkResolversOfThePriority100(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(TaggedGreeterResolver::class, TaggedGreeterResolver::class)
                ->addTag('controller.argument_value_resolver', ['priority' => 200]);
        });

        $resolvers = $this->resolvers($harness);

        self::assertInstanceOf(TaggedGreeterResolver::class, $resolvers[0], 'priority 200 comes first of the whole list');
    }

    #[Test]
    public function twoComponentResolversAreOrderedByPriority(): void
    {
        LateGreeterResolver::$greeter = null;
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(LateGreeterResolver::class, LateGreeterResolver::class)->addTag('controller.argument_value_resolver', ['priority' => -10]);
            $container->register(TaggedGreeterResolver::class, TaggedGreeterResolver::class)->addTag('controller.argument_value_resolver', ['priority' => 10]);
        });

        $arguments = $harness->argumentResolver()->getArguments(new Request(), static fn (Greeter $greeter): Response => new Response());

        self::assertSame(TaggedGreeterResolver::$greeter, $arguments[0], 'the higher priority answers first');
        self::assertNull(LateGreeterResolver::$greeter, 'the lower priority was never asked');
    }

    /**
     * @return list<ValueResolverInterface>
     */
    private function resolvers(ResolverHarness $harness): array
    {
        $resolver = $harness->argumentResolver();
        $property = new ReflectionProperty($resolver, 'argumentValueResolvers');

        $resolvers = $property->getValue($resolver);
        self::assertIsIterable($resolvers);

        return [...$resolvers];
    }
}

/**
 * @internal
 */
final class TaggedGreeterResolver implements ValueResolverInterface
{
    public static ?Greeter $greeter = null;

    public function resolve(Request $request, ArgumentMetadata $argument): array
    {
        self::$greeter = new Greeter();

        return $argument->getType() === Greeter::class ? [self::$greeter] : [];
    }
}

/**
 * @internal
 */
final class LateGreeterResolver implements ValueResolverInterface
{
    public static ?Greeter $greeter = null;

    public function resolve(Request $request, ArgumentMetadata $argument): array
    {
        self::$greeter = new Greeter();

        return $argument->getType() === Greeter::class ? [self::$greeter] : [];
    }
}
