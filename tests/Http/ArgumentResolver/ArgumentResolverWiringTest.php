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

use ArrayObject;
use Middag\Framework\Http\ArgumentResolver\ArgumentResolverDefinitions;
use Middag\Framework\Http\ArgumentResolver\FormRequestValueResolver;
use Middag\Framework\Http\ArgumentResolver\FormValueResolver;
use Middag\Framework\Http\ArgumentResolver\InertiaValueResolver;
use Middag\Framework\Http\ArgumentResolver\RouteScalarValueResolver;
use Middag\Framework\Http\ArgumentResolver\UnresolvableClosureArgumentValueResolver;
use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\Greeter;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\PayloadDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionObject;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\BackedEnumValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\DateTimeValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\DefaultValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\NotTaggedControllerValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\ServiceValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\SessionValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\UidValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\VariadicValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintViolation;

/**
 * The resolver list and its priorities are the table the framework documents,
 * and a component resolver is added by interface or by tag.
 *
 * @internal
 */
#[CoversClass(ArgumentResolverDefinitions::class)]
final class ArgumentResolverWiringTest extends TestCase
{
    #[Test]
    public function theListHasTheDocumentedOrder(): void
    {
        $classes = array_map(static fn (object $resolver): string => $resolver::class, $this->resolvers(ResolverHarness::build()));

        $position = static fn (string $class): int => (int) array_search($class, $classes, true);

        // 120, 110, 100 (registration order), 0, -50, -100, -150, -200, -250.
        $expected = [
            [RequestValueResolver::class, SessionValueResolver::class],
            [InertiaValueResolver::class, FormRequestValueResolver::class, FormValueResolver::class],
            [BackedEnumValueResolver::class, UidValueResolver::class, DateTimeValueResolver::class, RouteScalarValueResolver::class],
            [ServiceValueResolver::class],
            [DefaultValueResolver::class],
            [VariadicValueResolver::class],
            [NotTaggedControllerValueResolver::class],
            [UnresolvableClosureArgumentValueResolver::class],
        ];

        $flat = array_merge(...$expected);
        self::assertSame($flat, array_values(array_filter($classes, static fn (string $class): bool => in_array($class, $flat, true))));
        self::assertGreaterThan($position(RouteScalarValueResolver::class), $position(ServiceValueResolver::class));
    }

    #[Test]
    public function noResolverIsGivenTheFullContainer(): void
    {
        foreach ($this->resolvers(ResolverHarness::build()) as $resolver) {
            foreach ((new ReflectionObject($resolver))->getProperties() as $property) {
                $value = $property->getValue($resolver);
                self::assertNotInstanceOf(ContainerInterface::class, $value, $resolver::class);
            }
        }
    }

    #[Test]
    public function theRequestPayloadResolverUsesTheRequestSerializerAndNoTranslator(): void
    {
        $harness = ResolverHarness::build();
        $payload = $harness->container->get('argument_resolver.request_payload');
        $serializer = $harness->container->get(RequestSerializerDefinitions::SERIALIZER_ID);

        self::assertSame($serializer, (new ReflectionProperty($payload, 'serializer'))->getValue($payload));
        self::assertNull((new ReflectionProperty($payload, 'translator'))->getValue($payload));
        self::assertNotNull((new ReflectionProperty($payload, 'validator'))->getValue($payload));
    }

    #[Test]
    public function aComponentResolverIsAddedByTheInterface(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(GreeterValueResolver::class, GreeterValueResolver::class)->setAutoconfigured(true);
        });

        $arguments = $harness->argumentResolver()->getArguments(new Request(), static fn (Greeter $greeter): Response => new Response());

        // No Greeter service exists, so only the component resolver can have supplied it.
        self::assertInstanceOf(Greeter::class, $arguments[0]);
    }

    #[Test]
    public function aComponentResolverRunsBeforeTheServiceResolverAndAfterTheRouteScalars(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(GreeterValueResolver::class, GreeterValueResolver::class)
                ->addTag('controller.argument_value_resolver', ['priority' => 0]);
        });

        $classes = array_map(static fn (object $resolver): string => $resolver::class, $this->resolvers($harness));

        self::assertGreaterThan(array_search(RouteScalarValueResolver::class, $classes, true), array_search(GreeterValueResolver::class, $classes, true));
        self::assertLessThan(array_search(ServiceValueResolver::class, $classes, true), array_search(GreeterValueResolver::class, $classes, true));
    }

    #[Test]
    public function valueResolverPinsAndDisablesAResolverPerArgument(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
        });
        $resolver = $harness->argumentResolver();
        $request = new Request(attributes: ['id' => 'abc']);

        // Pinned to the default resolver: the raw route value is not coerced, so the default applies.
        $pinned = static fn (#[ValueResolver(DefaultValueResolver::class)] int $id = 5): null => null;
        self::assertSame([5], $resolver->getArguments($request, $pinned));

        // Disabling the route scalar resolver leaves the argument to the later resolvers.
        $disabled = static fn (#[ValueResolver(RouteScalarValueResolver::class, disabled: true)] int $id = 7): null => null;
        self::assertSame([7], $resolver->getArguments($request, $disabled));
    }

    #[Test]
    public function aQueryParameterIsResolvedByTheTargetedResolver(): void
    {
        $harness = ResolverHarness::build();
        $request = Request::create('/?term=abc');

        $arguments = $harness->argumentResolver()->getArguments($request, static fn (#[MapQueryParameter] string $term): null => null);

        self::assertSame(['abc'], $arguments);
    }

    #[Test]
    public function aRequestRefusedOnKernelControllerNeverReachesAnyResolverOrParsesTheBody(): void
    {
        $build = static function (ContainerBuilder $container): void {
            $container->register(GreeterValueResolver::class, GreeterValueResolver::class)->setAutoconfigured(true);
        };

        /** @var ArrayObject<int, string> $ran */
        $ran = new ArrayObject();
        $action = static function (#[MapRequestPayload] PayloadDto $dto, Greeter $greeter) use ($ran): Response {
            $ran[] = 'ran';

            return new Response('ok');
        };
        $malformed = static fn (): Request => Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{not json');

        // Red proof: without a refusal the same request is parsed and answers 400 from the body.
        GreeterValueResolver::$calls = 0;
        $open = ResolverHarness::build($build);

        try {
            $open->handle($malformed(), $action);
            self::fail('A malformed body must be refused when nothing refuses first.');
        } catch (BadRequestHttpException) {
            self::assertCount(0, $ran);
        }

        // A listener on kernel.controller (where the access gate runs) refuses: no resolver runs, no body is read.
        GreeterValueResolver::$calls = 0;
        $gated = ResolverHarness::build($build);
        $gated->dispatcher->addListener(KernelEvents::CONTROLLER, static function (): never {
            throw new AccessDeniedHttpException('refused');
        });

        try {
            $gated->handle($malformed(), $action);
            self::fail('The gate must refuse.');
        } catch (AccessDeniedHttpException) {
            self::assertSame(0, GreeterValueResolver::$calls);
            self::assertCount(0, $ran);
        }
    }

    #[Test]
    public function theFormRequestResolverReceivesTheContainerKeyMap(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(ViolationKeyMap::class, ViolationKeyMap::class)
                ->setArguments([[NotBlank::IS_BLANK_ERROR => 'host.required']]);
        });

        $resolver = null;

        foreach ($this->resolvers($harness) as $candidate) {
            if ($candidate instanceof FormRequestValueResolver) {
                $resolver = $candidate;
            }
        }

        self::assertInstanceOf(FormRequestValueResolver::class, $resolver);

        $keyMap = (new ReflectionProperty($resolver, 'keyMap'))->getValue($resolver);
        self::assertInstanceOf(ViolationKeyMap::class, $keyMap);

        $violation = new ConstraintViolation('blank', 'blank', [], null, 'title', '', null, NotBlank::IS_BLANK_ERROR, new NotBlank());
        self::assertSame('validation.host.required', $keyMap->keyFor($violation));
    }

    /**
     * @return list<ValueResolverInterface>
     */
    private function resolvers(ResolverHarness $harness): array
    {
        $argumentResolver = $harness->argumentResolver();
        $iterable = (new ReflectionProperty($argumentResolver, 'argumentValueResolvers'))->getValue($argumentResolver);

        return array_values([...$iterable]);
    }
}
